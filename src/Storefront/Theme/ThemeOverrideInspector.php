<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Storefront\Theme;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;
use Twig\Environment;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\Expression\BlockReferenceExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\ParentExpression;
use Twig\Node\IncludeNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;

/**
 * Finds templates of themes (and other extensions placed above Nosto) that replace one of Nosto's storefront blocks
 * without calling parent(), so that Nosto's part of the block is not rendered.
 */
class ThemeOverrideInspector
{
    public const NAMESPACE = 'NostoIntegration';

    private const CACHE_PREFIX = 'nosto_integration_theme_override_check_';

    private const CACHE_LIFETIME = 86400;

    /**
     * Nosto templates that render the Nosto part of a block, so a theme can include them instead of calling parent()
     */
    private const RESTORING_TEMPLATES = [
        'component_filter_panel_items' => ['storefront/component/listing/nosto-filter-items.html.twig'],
    ];

    public function __construct(
        private readonly Environment $twig,
        private readonly NamespaceHierarchyBuilder $namespaceHierarchyBuilder,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly string $viewsDirectory = __DIR__ . '/../../Resources/views',
    ) {
    }

    /**
     * Logs a warning for every lost block of the current template order. Runs once a day per scope (such as a sales
     * channel and its theme), and once a day per template order, so that most requests only read one cache item.
     */
    public function warnAboutLostBlocks(string $scope = ''): void
    {
        try {
            $this->cache->get(
                self::CACHE_PREFIX . 'scope_' . md5($scope),
                function (ItemInterface $item): bool {
                    $item->expiresAfter(self::CACHE_LIFETIME);
                    $this->checkTemplateOrder();

                    return true;
                },
            );
        } catch (Throwable $exception) {
            $this->logger->warning('Nosto: could not check the theme templates: ' . $exception->getMessage());
        }
    }

    private function checkTemplateOrder(): void
    {
        $namespaces = $this->getNamespacesAboveNosto(
            array_keys($this->namespaceHierarchyBuilder->buildHierarchy()),
        );
        if ($namespaces === []) {
            return;
        }

        $this->cache->get(
            self::CACHE_PREFIX . md5(implode(',', $namespaces)),
            function (ItemInterface $item) use ($namespaces): bool {
                $item->expiresAfter(self::CACHE_LIFETIME);

                foreach ($this->findLostBlocks($namespaces) as $lostBlock) {
                    $this->logger->warning(
                        sprintf(
                            'Nosto: "%s" replaces block "%s" without parent(), so Nosto\'s part of it is not rendered. '
                            . 'See "Templates the plugin extends" in the plugin README.',
                            $lostBlock['template'],
                            $lostBlock['block'],
                        ),
                        $lostBlock,
                    );
                }

                return true;
            },
        );
    }

    /**
     * @param list<string> $hierarchy Namespaces in Shopware's order, the first one wins
     * @return list<string>
     */
    public function getNamespacesAboveNosto(array $hierarchy): array
    {
        $index = array_search(self::NAMESPACE, $hierarchy, true);

        return $index === false ? [] : array_slice($hierarchy, 0, $index);
    }

    /**
     * @param list<string> $namespaces Namespaces whose templates win over Nosto's
     * @return list<array{template: string, block: string}>
     */
    public function findLostBlocks(array $namespaces): array
    {
        $lostBlocks = [];

        foreach ($this->getNostoTemplates() as $path) {
            $nosto = $this->parse('@' . self::NAMESPACE . '/' . $path);
            $core = $this->parse('@Storefront/' . $path);
            if ($nosto === null || $core === null) {
                continue;
            }

            $coreParents = $this->getParentBlocks($core);
            $blocks = $this->getOverriddenBlocks($nosto, $core);

            foreach ($namespaces as $namespace) {
                $template = '@' . $namespace . '/' . $path;
                $theme = $this->parse($template);
                if ($theme === null) {
                    continue;
                }

                $lostInTemplate = [];
                foreach ($blocks as $block) {
                    $chain = $this->getBlockChain($block, $coreParents);
                    if (array_intersect($chain, $lostInTemplate) !== []) {
                        // A block around it is reported already
                        continue;
                    }

                    if ($this->isLost($theme, $chain)) {
                        $lostInTemplate[] = $block;
                        $lostBlocks[] = [
                            'template' => $template,
                            'block' => $block,
                        ];
                    }
                }
            }
        }

        return $lostBlocks;
    }

    /**
     * @return list<string> Paths of Nosto's templates that extend one of Shopware's, such as storefront/base.html.twig
     */
    private function getNostoTemplates(): array
    {
        if (!is_dir($this->viewsDirectory . '/storefront')) {
            return [];
        }

        $paths = [];
        $files = (new Finder())->files()->in($this->viewsDirectory . '/storefront')->name('*.html.twig')->sortByName();
        foreach ($files as $file) {
            $path = 'storefront/' . str_replace('\\', '/', $file->getRelativePathname());
            if ($this->twig->getLoader()->exists('@Storefront/' . $path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private function parse(string $name): ?ModuleNode
    {
        try {
            if (!$this->twig->getLoader()->exists($name)) {
                return null;
            }

            return $this->twig->parse($this->twig->tokenize($this->twig->getLoader()->getSourceContext($name)));
        } catch (Throwable $exception) {
            $this->logger->warning(sprintf('Nosto: could not parse "%s": %s', $name, $exception->getMessage()));

            return null;
        }
    }

    /**
     * Blocks of Shopware's template that Nosto overrides, outer blocks first.
     *
     * @return list<string>
     */
    private function getOverriddenBlocks(ModuleNode $nosto, ModuleNode $core): array
    {
        $coreParents = $this->getParentBlocks($core);
        $coreBlocks = $this->getBlocks($core);
        $blocks = [];

        foreach (array_keys($this->getBlocks($nosto)) as $name) {
            if (isset($coreBlocks[$name])) {
                $blocks[(string) $name] = count($this->getBlockChain((string) $name, $coreParents));
            }
        }
        asort($blocks);

        return array_keys($blocks);
    }

    /**
     * @param array<string, string> $parents
     * @return list<string> The block and the blocks around it, outermost first
     */
    private function getBlockChain(string $block, array $parents): array
    {
        $chain = [$block];
        while (isset($parents[$chain[0]]) && !in_array($parents[$chain[0]], $chain, true)) {
            array_unshift($chain, $parents[$chain[0]]);
        }

        return $chain;
    }

    /**
     * Follows the blocks around the Nosto block, from the outermost one, as Twig renders them.
     *
     * @param list<string> $chain
     */
    private function isLost(ModuleNode $theme, array $chain): bool
    {
        if (!$theme->hasNode('parent')) {
            // The template replaces Shopware's and Nosto's templates as a whole
            return true;
        }

        $blocks = $this->getBlocks($theme);
        $block = $chain[array_key_last($chain)];

        foreach ($chain as $index => $name) {
            if (!isset($blocks[$name])) {
                continue;
            }

            if (
                $this->containsNode($blocks[$name], ParentExpression::class)
                || $this->includesRestoringTemplate($blocks[$name], $block)
            ) {
                continue;
            }

            if ($name === $block) {
                return true;
            }

            $innerBlocks = array_slice($chain, $index + 1);
            if (array_intersect($this->getReferencedBlocks($blocks[$name], $blocks), $innerBlocks) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, BlockNode>
     */
    private function getBlocks(ModuleNode $module): array
    {
        $blocks = [];
        foreach ($module->getNode('blocks') as $name => $node) {
            $block = $this->findBlockNode($node);
            if ($block !== null) {
                $blocks[(string) $name] = $block;
            }
        }

        return $blocks;
    }

    private function findBlockNode(Node $node): ?BlockNode
    {
        if ($node instanceof BlockNode) {
            return $node;
        }

        foreach ($node as $child) {
            $block = $this->findBlockNode($child);
            if ($block !== null) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> Name of each nested block => name of the block it is in
     */
    private function getParentBlocks(ModuleNode $module): array
    {
        $parents = [];
        foreach ($this->getBlocks($module) as $name => $block) {
            foreach ($this->getDirectReferences($block) as $child) {
                $parents[$child] = $name;
            }
        }

        return $parents;
    }

    /**
     * @param array<string, BlockNode> $blocks
     * @return list<string> Blocks rendered inside the block, also through its nested blocks
     */
    private function getReferencedBlocks(BlockNode $block, array $blocks): array
    {
        $found = [];
        $queue = $this->getDirectReferences($block);

        while ($queue !== []) {
            $name = array_shift($queue);
            if (in_array($name, $found, true)) {
                continue;
            }

            $found[] = $name;
            if (isset($blocks[$name])) {
                array_push($queue, ...$this->getDirectReferences($blocks[$name]));
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function getDirectReferences(Node $node): array
    {
        $references = [];
        foreach ($node as $child) {
            if ($child instanceof BlockReferenceNode) {
                $references[] = (string) $child->getAttribute('name');

                continue;
            }

            // {{ block('name') }} of the same template
            if (
                $child instanceof BlockReferenceExpression
                && !$child->hasNode('template')
                && $child->getNode('name') instanceof ConstantExpression
            ) {
                $references[] = (string) $child->getNode('name')->getAttribute('value');

                continue;
            }

            array_push($references, ...$this->getDirectReferences($child));
        }

        return $references;
    }

    /**
     * A theme can include the Nosto template that renders the Nosto part of the block, such as
     * nosto-filter-items.html.twig for component_filter_panel_items. Other Nosto templates do not restore the block.
     */
    private function includesRestoringTemplate(Node $node, string $block): bool
    {
        $templates = self::RESTORING_TEMPLATES[$block] ?? [];
        if ($templates === []) {
            return false;
        }

        foreach ($node as $child) {
            if ($child instanceof IncludeNode && $this->isTemplate($child->getNode('expr'), $templates)) {
                return true;
            }

            // {{ include('...') }} and {{ sw_include('...') }}
            if (
                $child instanceof FunctionExpression
                && in_array($child->getAttribute('name'), ['include', 'sw_include'], true)
                && $this->isTemplate($this->getFirstArgument($child), $templates)
            ) {
                return true;
            }

            if ($this->includesRestoringTemplate($child, $block)) {
                return true;
            }
        }

        return false;
    }

    private function getFirstArgument(FunctionExpression $function): ?Node
    {
        foreach ($function->getNode('arguments') as $argument) {
            return $argument;
        }

        return null;
    }

    /**
     * @param list<string> $templates
     */
    private function isTemplate(?Node $expression, array $templates): bool
    {
        if (!$expression instanceof ConstantExpression) {
            return false;
        }

        // sw_include resolves the name while parsing, so it can name a theme's copy of Nosto's template
        if (!preg_match('#^@[^/]+/(storefront/.+)$#', (string) $expression->getAttribute('value'), $match)) {
            return false;
        }

        return in_array($match[1], $templates, true);
    }

    /**
     * @param class-string<Node> $class
     */
    private function containsNode(Node $node, string $class): bool
    {
        foreach ($node as $child) {
            if ($child instanceof $class || $this->containsNode($child, $class)) {
                return true;
            }
        }

        return false;
    }
}
