(() => {
    'use strict';

    if (window.__mmrRuntimeInstalled) {
        return;
    }

    window.__mmrRuntimeInstalled = true;

    const projectIconPlaceholder = document.currentScript?.dataset.mmrProjectIconPlaceholder ?? '';
    let headerScrollFrame = null;

    // Mouse and keyboard both dispatch click. Leave focus and idle controls alone.
    document.addEventListener('click', (event) => {
        const button = event.target instanceof Element
            ? event.target.closest('.mmr-table-scroll-ctn button.mmr-row-action[data-loading]')
            : null;
        if (['versions', 'install_latest', 'update', 'uninstall'].includes(button?.dataset.mmrSwrRowAction)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    // Image errors do not bubble, so one capture-phase listener replaces a
    // large inline onerror attribute on every catalog row/tile and survives morphs.
    document.addEventListener('error', (event) => {
        const image = event.target;

        if (
            !(image instanceof HTMLImageElement)
            || !image.matches('.mmr-table-scroll-ctn .fi-ta-image img')
        ) {
            return;
        }

        const source = image.currentSrc || image.src;
        if (!projectIconPlaceholder || !source || source === projectIconPlaceholder) {
            return;
        }

        image.src = projectIconPlaceholder;
    }, true);

    // PHP emits only this event name after a pagination change. The sizeable
    // geometry/animation body is downloaded once with the immutable asset.
    window.addEventListener('mmr:scroll-header', () => {
        if (headerScrollFrame !== null) {
            cancelAnimationFrame(headerScrollFrame);
        }

        headerScrollFrame = requestAnimationFrame(() => {
            headerScrollFrame = requestAnimationFrame(() => {
                headerScrollFrame = null;

                // The stock Filament page header contains this page's title;
                // the schema header remains a fallback for customized views.
                const header = document.querySelector('.fi-page .fi-header')
                    ?? document.querySelector('.mmr-page-header');
                if (!header) {
                    return;
                }

                const topbarHeight = document.querySelector('.fi-topbar')
                    ?.getBoundingClientRect().height ?? 0;
                const top = window.scrollY + header.getBoundingClientRect().top - topbarHeight - 16;

                window.scrollTo({ top: Math.max(top, 0), behavior: 'smooth' });
            });
        });
    });

    document.addEventListener('livewire:navigating', () => {
        if (headerScrollFrame !== null) {
            cancelAnimationFrame(headerScrollFrame);
            headerScrollFrame = null;
        }
    });
})();
