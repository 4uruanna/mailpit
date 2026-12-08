/*
 * Script du Dashboard (servi par GET /v1/app/assets/dashboard.js, seul script autorisé par la CSP).
 * Chargé sans « defer » dans le <head> : le thème est appliqué avant le premier affichage de la page
 * (pas de flash clair puis sombre). Le reste attend que la page soit chargée.
 *
 *  - Thème clair / sombre : celui du système par défaut (prefers-color-scheme). Le bouton
 *    [data-theme-toggle] du header passe de l'un à l'autre. Le choix est mis sur <html data-theme="…">
 *    (règles de dashboard.css) et gardé par le navigateur (localStorage), pour toutes les pages
 *    et les autres onglets.
 *  - Menu sur petit écran : [data-nav-toggle] ouvre la barre latérale en tiroir (classe « nav-open »
 *    sur <html>) ; [data-nav-close], la touche Échap ou un lien du menu la ferment.
 *  - [data-copy] : copie dans le presse-papiers le texte de l'élément [data-copy-source] du même
 *    bloc .copy-field (jeton, mot de passe provisoire, commande curl), puis affiche « Copié ».
 *  - <form data-confirm="Message ?"> : demande confirmation avant l'envoi.
 *    Dans le message, {n} est remplacé par le nombre de cases « ids[] » cochées dans le formulaire.
 *  - <form data-selection> : formulaire à cases à cocher « ids[] ». La case [data-select-all]
 *    coche ou décoche toutes les autres ; [data-selection-count] affiche le nombre de cases
 *    cochées ; les boutons [data-needs-selection] sont désactivés tant que rien n'est coché.
 *    Avec autocomplete="off", le navigateur ne recoche pas les cases au retour sur la page.
 */
'use strict';

(function () {
    var THEME_KEY = 'dashboard-theme';
    var root = document.documentElement;
    var systemDark = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    /** Thème choisi avec le bouton : « light », « dark », ou null (celui du système). */
    function savedTheme() {
        try {
            var theme = window.localStorage.getItem(THEME_KEY);
            return theme === 'light' || theme === 'dark' ? theme : null;
        } catch (error) {
            return null; // stockage bloqué par le navigateur
        }
    }

    /** Thème affiché : le choix de <html data-theme>, sinon celui du système. */
    function currentTheme() {
        var theme = root.getAttribute('data-theme');
        if (theme === 'light' || theme === 'dark') {
            return theme;
        }
        return systemDark !== null && systemDark.matches ? 'dark' : 'light';
    }

    function refreshThemeToggles() {
        var dark = currentTheme() === 'dark';
        document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
            button.setAttribute('aria-pressed', dark ? 'true' : 'false');
            button.title = dark ? 'Passer en mode clair' : 'Passer en mode sombre';
        });
    }

    function applyTheme(theme) {
        if (theme === null) {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', theme);
        }
        refreshThemeToggles();
    }

    applyTheme(savedTheme());

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest ? event.target.closest('[data-theme-toggle]') : null;
        if (!toggle) {
            return;
        }
        var theme = currentTheme() === 'dark' ? 'light' : 'dark';
        applyTheme(theme);
        try {
            window.localStorage.setItem(THEME_KEY, theme);
        } catch (error) {
            // Stockage bloqué : le choix vaut pour cette page seulement.
        }
    });

    // Choix fait dans un autre onglet.
    window.addEventListener('storage', function (event) {
        if (event.key === THEME_KEY || event.key === null) {
            applyTheme(savedTheme());
        }
    });

    // Thème du système changé : le bouton suit, si aucun thème n'a été choisi.
    if (systemDark !== null && systemDark.addEventListener) {
        systemDark.addEventListener('change', refreshThemeToggles);
    }

    // Menu en tiroir (petits écrans).
    function setNav(open) {
        root.classList.toggle('nav-open', open);
        document.querySelectorAll('[data-nav-toggle]').forEach(function (button) {
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        if (open) {
            var first = document.querySelector('#sidebar .nav-item');
            if (first) {
                first.focus();
            }
        }
    }

    document.addEventListener('click', function (event) {
        if (!event.target.closest) {
            return;
        }
        if (event.target.closest('[data-nav-toggle]')) {
            setNav(!root.classList.contains('nav-open'));
        } else if (event.target.closest('[data-nav-close]') || (root.classList.contains('nav-open') && event.target.closest('#sidebar a'))) {
            setNav(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && root.classList.contains('nav-open')) {
            setNav(false);
            var toggle = document.querySelector('[data-nav-toggle]');
            if (toggle) {
                toggle.focus();
            }
        }
    });

    // Copie dans le presse-papiers.
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (error) {
                ok = false;
            }
            document.body.removeChild(area);
            if (ok) {
                resolve();
            } else {
                reject(new Error('copie impossible'));
            }
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-copy]') : null;
        if (!button) {
            return;
        }
        var field = button.closest('.copy-field');
        var source = field ? field.querySelector('[data-copy-source]') : null;
        if (!source) {
            return;
        }
        copyText(source.textContent.trim()).then(function () {
            button.classList.add('copied');
            button.setAttribute('aria-label', 'Copié');
            window.clearTimeout(button.copyTimer);
            button.copyTimer = window.setTimeout(function () {
                button.classList.remove('copied');
                button.setAttribute('aria-label', 'Copier');
            }, 1600);
        }, function () {
            // Copie refusée : le texte reste sélectionnable à la main (user-select: all).
            var range = document.createRange();
            range.selectNodeContents(source);
            var selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(range);
        });
    });

    function boxes(form) {
        return Array.prototype.slice.call(form.querySelectorAll('input[type="checkbox"][name="ids[]"]'));
    }

    function checkedCount(form) {
        return boxes(form).filter(function (box) { return box.checked; }).length;
    }

    function refresh(form) {
        var all = boxes(form);
        var count = checkedCount(form);

        form.querySelectorAll('[data-selection-count]').forEach(function (element) {
            element.textContent = String(count);
        });
        form.querySelectorAll('[data-needs-selection]').forEach(function (button) {
            button.disabled = count === 0;
        });
        form.querySelectorAll('[data-select-all]').forEach(function (selectAll) {
            selectAll.checked = all.length > 0 && count === all.length;
            selectAll.indeterminate = count > 0 && count < all.length;
        });
        all.forEach(function (box) {
            var row = box.closest('tr');
            if (row) {
                row.classList.toggle('selected', box.checked);
            }
        });
    }

    document.addEventListener('change', function (event) {
        var target = event.target;
        var form = target.form;
        if (!form || !form.hasAttribute('data-selection')) {
            return;
        }
        if (target.hasAttribute('data-select-all')) {
            boxes(form).forEach(function (box) { box.checked = target.checked; });
        }
        refresh(form);
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var message = form.getAttribute('data-confirm');
        if (!message) {
            return;
        }
        if (form.hasAttribute('data-selection')) {
            var count = checkedCount(form);
            if (count === 0) {
                event.preventDefault();
                window.alert('Sélectionnez au moins un mail.');
                return;
            }
            message = message.replace('{n}', String(count));
        }
        if (!window.confirm(message)) {
            event.preventDefault();
        }
    });

    // Écran élargi : le tiroir n'a plus lieu d'être.
    var wide = window.matchMedia ? window.matchMedia('(min-width: 961px)') : null;
    if (wide !== null && wide.addEventListener) {
        wide.addEventListener('change', function (event) {
            if (event.matches) {
                setNav(false);
            }
        });
    }

    function init() {
        refreshThemeToggles();
        document.querySelectorAll('form[data-selection]').forEach(refresh);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Retour sur la page (bouton Précédent, rechargement) : le navigateur peut remettre l'état des
    // cases après init(), sans événement « change ». Sans cette mise à jour, la case de l'en-tête,
    // le compteur et le bouton Supprimer ne correspondraient plus aux cases cochées.
    window.addEventListener('pageshow', init);
})();
