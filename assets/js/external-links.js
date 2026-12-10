(function () {
    function updateExternalLinks(root = document) {
        const links = root.querySelectorAll('a[href]');

        links.forEach(link => {
            try {
                const url = new URL(link.href, window.location.href);

                if (!['http:', 'https:'].includes(url.protocol)) return;

                const currentHost = window.location.hostname.replace(/^www\./i, '');
                const linkHost = url.hostname.replace(/^www\./i, '');

                if (linkHost === currentHost) return;

                link.setAttribute('target', '_blank');
                link.relList.add('noopener');

            } catch (error) {
                // Ignore invalid URLs.
            }
        });
    }

    function init() {
        updateExternalLinks();

        // Support dynamically generated links.
        const observer = new MutationObserver(mutations => {
            mutations.forEach(mutation => {
                if (mutation.type === 'attributes') {
                    const link = mutation.target;

                    if (link.matches('a[href]')) {
                        updateExternalLinks(link.parentElement || document);
                    }
                    return;
                }

                mutation.addedNodes.forEach(node => {
                    if (node.nodeType !== 1) return;

                    if (node.matches('a[href]')) {
                        updateExternalLinks(node.parentElement || document);
                    } else {
                        updateExternalLinks(node);
                    }
                });
            });
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['href']
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();