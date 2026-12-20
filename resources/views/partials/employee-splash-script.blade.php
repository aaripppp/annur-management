<script>
    (() => {
        let splashEnabled = false;

        try {
            const isStandalone = window.matchMedia('(display-mode: standalone)').matches
                || window.navigator.standalone === true;
            const alreadyShown = sessionStorage.getItem('annur:employee:splash') === '1';

            if (isStandalone && ! alreadyShown) {
                sessionStorage.setItem('annur:employee:splash', '1');
                splashEnabled = true;
            }
        } catch (error) {
            splashEnabled = false;
        }

        if (! splashEnabled) {
            return;
        }

        document.documentElement.classList.add('employee-splash-enabled');

        const MIN_DURATION = 1500;
        const FAILSAFE_DURATION = 2500;

        let renderStart = null;
        let domReady = false;
        let hidden = false;

        const hideSplash = () => {
            if (hidden) {
                return;
            }

            hidden = true;
            const splash = document.getElementById('employee-splash');

            if (splash) {
                splash.classList.add('is-hiding');
            }

            window.setTimeout(() => {
                splash?.remove();
                document.documentElement.classList.remove('employee-splash-enabled');
            }, 160);
        };

        const attemptHide = () => {
            if (hidden || renderStart === null || ! domReady) {
                return;
            }

            const remaining = MIN_DURATION - (performance.now() - renderStart);

            if (remaining <= 0) {
                hideSplash();
            } else {
                window.setTimeout(attemptHide, remaining);
            }
        };

        requestAnimationFrame(() => requestAnimationFrame(() => {
            renderStart = performance.now();
            attemptHide();
        }));

        const markDomReady = () => {
            domReady = true;
            attemptHide();
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', markDomReady, { once: true });
        } else {
            markDomReady();
        }

        window.setTimeout(hideSplash, FAILSAFE_DURATION);
    })();
</script>
