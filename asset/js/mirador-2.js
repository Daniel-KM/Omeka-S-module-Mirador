'use strict';

(function () {
    const init = () => {
        Object.keys(miradors).forEach(viewerId => {
            Mirador(miradors[viewerId]);
        });
    };

    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', init) : init();
})();
