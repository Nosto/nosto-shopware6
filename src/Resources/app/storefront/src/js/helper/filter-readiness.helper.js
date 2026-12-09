/**
 * Shopware 6.7.14+ renders filter controls disabled until FilterBase finishes
 * initialization. Prebuilt overrides can still bundle an older FilterBase.
 */
export default function markFilterReady(element) {
    const loadingControls = element.querySelectorAll('[data-filter-loading]');
    if (!loadingControls.length) {
        return;
    }

    element.removeAttribute('aria-busy');
    loadingControls.forEach(control => {
        control.removeAttribute('disabled');
        control.removeAttribute('data-filter-loading');
    });
}
