export default class NostoAnalytics extends window.PluginBaseClass {
    init() {
        this.attachClickEvent();
    }

    getTrackedProduct(target) {
        const wrapper = target.closest('[nosto-analytics="true"]');

        if (wrapper) {
            return {
                element: wrapper,
                data: {
                    dataSource: wrapper.getAttribute('data-source'),
                    productNumber: wrapper.getAttribute('product-number'),
                    productId: wrapper.getAttribute('product-id'),
                    categoryId: wrapper.getAttribute('category-id'),
                },
            };
        }

        // A theme replaced the block with the wrapper. Shopware's product box still has the product id.
        const box = target.closest('.product-box[data-product-information]');

        if (!box || !box.closest('.cms-element-product-listing-wrapper')) {
            return null;
        }

        const listing = this.getListingData(box);

        if (!listing.dataSource) {
            return null;
        }

        let productId = null;
        try {
            productId = JSON.parse(box.getAttribute('data-product-information'))?.id ?? null;
        } catch {
            return null;
        }

        if (!productId) {
            return null;
        }

        return {
            element: box,
            data: {
                dataSource: listing.dataSource,
                // The server looks the number up when it needs it
                productNumber: null,
                productId,
                categoryId: listing.categoryId,
            },
        };
    }

    getListingData(box) {
        // Shopware replaces the listing when shoppers filter, sort or change the page, and the results can switch
        // between Nosto and Shopware. The element in the listing is replaced with them, so it matches the results.
        const listing = box.closest('.cms-element-product-listing')?.querySelector('[data-nosto-listing="true"]');

        // Without the element, the source of the results shown is unknown, so the click is not tracked
        return {
            dataSource: listing?.getAttribute('data-source') || null,
            categoryId: listing?.getAttribute('category-id') || null,
        };
    }

    async trackProductClick(productData) {
        const sessionId = this.getCookie('2c.cId');
        const searchQuery = document.querySelector('.nosto_search_term')?.textContent?.trim()
            || new URLSearchParams(window.location.search).get('search');
        const category = document.querySelector('.nosto_category')?.querySelector('.category_string')?.textContent?.trim() || window.location.pathname;
        const resultId = document.querySelector('.nosto_result_id')?.textContent?.trim() || null;
        const searchType = document.querySelector('.nosto_search_type')?.textContent?.trim() || null;
        const searchTypeReason = document.querySelector('.nosto_search_type_reason')?.textContent?.trim() || null;

        const trackingType = searchQuery ? 'search' : category ? 'category' : 'unknown';

        if (!sessionId || !productData.dataSource || !productData.productId) {
            throw new Error('Missing required attributes: dataSource, 2c.cId, or productId');
        }

        const body = {
            ...productData,
            sessionId,
            trackingType,
            resultId,
            ...(trackingType === 'search'
                ? {
                    query: searchQuery,
                    ...(searchType ? {searchType} : {}),
                    ...(searchTypeReason ? {searchTypeReason} : {}),
                }
                : {category}),
        };

        const apiRoute = window.router['frontend.nosto.analytics-tracking'];

        if (!apiRoute) {
            throw new Error('API Route is undefined.');
        }

        let response = await fetch(apiRoute, {
            method: 'POST',
            // The click usually opens the product page, which would cancel a normal request
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(body),
        });

        if (response.status === 301 || response.status === 405) {
            let newUrl = response.headers.get('Location');

            if (!newUrl) {
                newUrl = response.url;
            }

            if (newUrl) {
                response = await fetch(newUrl, {
                    method: 'POST',
                    keepalive: true,
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(body),
                });
            } else {
                throw new Error('`Location` header!');
            }
        }

        if (!response.ok) {
            throw new Error('Tracking failed, no response received.');
        }
    }

    attachClickEvent() {
        document.addEventListener('click', async (event) => {
            const product = this.getTrackedProduct(event.target);

            if (!product) return;
            if (product.element.hasAttribute('data-tracking-in-progress')) return;

            product.element.setAttribute('data-tracking-in-progress', 'true');
            try {
                await this.trackProductClick(product.data);
            } catch (error) {
                console.error('Error tracking product:', error);
            }
            product.element.removeAttribute('data-tracking-in-progress');
        }, true);
    }

    getCookie(name) {
        const cookies = document.cookie.split('; ');
        for (const cookie of cookies) {
            const [key, value] = cookie.split('=');
            if (key === name) {
                return value;
            }
        }
        return null;
    }
}
