/**
 * Adds BetterNavigator to statically published pages.
 *
 * The static build can't know who is viewing the page, so it only contains a script tag for this file.
 * The tag's data-better-navigator-url attribute points at BetterNavigatorController (_betternavigator/{PageID}),
 * which returns the navigator for the current viewer (or 204 for anonymous visitors).
 */
(function () {
    var loader = document.currentScript || document.querySelector('script[data-better-navigator-url]');
    if (!loader || document.getElementById('BetterNavigator')) {
        return;
    }
    var url = loader.getAttribute('data-better-navigator-url');
    if (!url || !window.fetch) {
        return;
    }

    function insertNavigator(html) {
        var template = document.createElement('template');
        template.innerHTML = html;

        // Scripts added with innerHTML don't run, so recreate them
        var scripts = template.content.querySelectorAll('script');
        Array.prototype.forEach.call(scripts, function (old) {
            var script = document.createElement('script');
            Array.prototype.forEach.call(old.attributes, function (attr) {
                script.setAttribute(attr.name, attr.value);
            });
            script.text = old.text;
            old.parentNode.replaceChild(script, old);
        });

        document.body.appendChild(template.content);
    }

    function load() {
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                return response.status === 200 ? response.json() : null;
            })
            .then(function (data) {
                if (data && data.html && !document.getElementById('BetterNavigator')) {
                    insertNavigator(data.html);
                }
            })
            .catch(function () { /* the navigator is optional, fail silently */ });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', load);
    } else {
        load();
    }
})();
