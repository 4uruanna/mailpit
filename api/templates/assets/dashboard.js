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
 *  - [data-option-search] : champ de recherche d'une liste déroulante (.dropdown : adresses du
 *    filtre des mails). Il n'est affiché que par ce script ([hidden] dans la page). Seules restent
 *    les options [data-option="texte"] qui contiennent tous les mots tapés (sans tenir compte des
 *    majuscules ni des accents) ; [data-option-none] s'affiche si aucune ne correspond. Les
 *    options cochées puis masquées restent cochées. Entrée n'envoie pas le filtre ; Échap ferme
 *    la liste. Le champ prend le focus à l'ouverture de la liste (souris ou pavé tactile seulement :
 *    sur un écran tactile, le clavier masquerait la liste).
 *  - [data-auto-refresh="URL"] : bloc relu toutes les 5 secondes, tant que l'onglet est visible
 *    (listes de mails, derniers mails de l'Accueil). L'URL est celle de la page avec ?auto=1, qui
 *    ne prolonge pas la session ni ne prend le message flash en attente (DashboardMiddleware).
 *    Chaque zone [data-refresh-region="nom"] du bloc est remplacée par celle du même nom de la page
 *    relue, si elle a changé : les cases « ids[] » cochées le restent (une case d'un mail qui n'est
 *    plus dans la liste disparaît avec lui), le focus est rendu au même élément. Une zone
 *    [data-refresh-when-idle] (les filtres) n'est remplacée que si on n'est pas en train de s'en
 *    servir : liste déroulante ouverte, focus dans un champ, ou case ou menu modifiés depuis
 *    l'affichage.
 *    Redirigée (session expirée), la page est rechargée : elle mène à la connexion. Une erreur
 *    400 à 499 (liste supprimée, accès retiré) arrête l'actualisation ; une autre erreur (serveur,
 *    réseau) est réessayée au tour suivant.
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
        // Filtre modifié (case, menu) : l'actualisation automatique n'y touche plus (inUse()).
        // La recherche n'en fait pas partie (sans « name ») : elle est gardée (replaceRegion()).
        var idle = target.name && target.closest ? target.closest('[data-refresh-when-idle]') : null;
        if (idle) {
            idle.dirty = true;
        }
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

    // Recherche dans une liste déroulante ([data-option-search]).

    /** Texte comparé : en minuscules, sans accents. */
    function fold(text) {
        var value = String(text).toLowerCase();
        return value.normalize ? value.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : value;
    }

    function filterOptions(search) {
        var menu = search.closest('.menu');
        if (!menu) {
            return;
        }
        var words = fold(search.value).split(/\s+/).filter(function (word) { return word !== ''; });
        var shown = 0;
        menu.querySelectorAll('[data-option]').forEach(function (option) {
            var text = fold(option.getAttribute('data-option'));
            var match = words.every(function (word) { return text.indexOf(word) !== -1; });
            option.hidden = !match;
            if (match) {
                shown++;
            }
        });
        menu.querySelectorAll('[data-option-none]').forEach(function (none) {
            none.hidden = shown > 0;
        });
    }

    document.addEventListener('input', function (event) {
        if (event.target.matches && event.target.matches('[data-option-search]')) {
            filterOptions(event.target);
        }
    });

    document.addEventListener('keydown', function (event) {
        var dropdown = event.target.closest ? event.target.closest('details.dropdown[open]') : null;
        if (!dropdown) {
            return;
        }
        if (event.key === 'Enter' && event.target.matches('[data-option-search]')) {
            event.preventDefault(); // pas d'envoi du filtre en cours de recherche
        } else if (event.key === 'Escape') {
            dropdown.open = false;
            var summary = dropdown.querySelector('summary');
            if (summary) {
                summary.focus();
            }
        }
    });

    var finePointer = window.matchMedia ? window.matchMedia('(pointer: fine)') : null;

    // « toggle » ne remonte pas : écouté en phase de capture.
    document.addEventListener('toggle', function (event) {
        var dropdown = event.target;
        if (!dropdown.matches || !dropdown.matches('details.dropdown') || !dropdown.open) {
            return;
        }
        var search = dropdown.querySelector('.menu-search:not([hidden]) [data-option-search]');
        if (search && (finePointer === null || finePointer.matches)) {
            search.focus();
        }
    }, true);

    // Actualisation automatique ([data-auto-refresh]).
    var REFRESH_DELAY = 5000;

    /** HTML de chaque zone tel que servi, avant toute retouche du script (cases, boutons, recherche). */
    function captureRegions(root) {
        root.querySelectorAll('[data-refresh-region]').forEach(function (region) {
            if (region.serverHtml === undefined) {
                region.serverHtml = region.innerHTML;
            }
        });
    }

    /** Ce que le script ajoute à la page servie : recherche affichée, état des sélections. */
    function enhance(root) {
        root.querySelectorAll('.menu-search[hidden]').forEach(function (search) {
            search.hidden = false;
        });
        root.querySelectorAll('form[data-selection]').forEach(refresh);
    }

    /**
     * La zone sert en ce moment : elle n'est pas remplacée ([data-refresh-when-idle]). Le focus sur un
     * bouton ou un lien n'empêche rien : il est rendu au même élément après le remplacement.
     */
    function inUse(region) {
        var active = document.activeElement;
        return region.dirty === true
            || region.querySelector('details[open]') !== null
            || (active !== null && region.contains(active) && /^(INPUT|SELECT|TEXTAREA)$/.test(active.tagName));
    }

    /** Fonction qui reconnaît, dans la zone remplacée, l'élément qui avait le focus (ou null). */
    function focusMatcher(region) {
        var active = document.activeElement;
        if (!active || active === region || !region.contains(active)) {
            return null;
        }
        return function (element) {
            return element.tagName === active.tagName
                && element.getAttribute('name') === active.getAttribute('name')
                && element.getAttribute('value') === active.getAttribute('value')
                && element.getAttribute('href') === active.getAttribute('href')
                && element.hasAttribute('data-select-all') === active.hasAttribute('data-select-all');
        };
    }

    function replaceRegion(region, html) {
        var checked = Object.create(null);
        region.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
            if (box.checked) {
                checked[box.value] = true;
            }
        });
        var searches = Array.prototype.map.call(region.querySelectorAll('[data-option-search]'), function (search) {
            return search.value;
        });
        var focused = focusMatcher(region);

        region.innerHTML = html;
        region.serverHtml = html;
        region.dirty = false;

        region.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
            box.checked = checked[box.value] === true;
        });
        enhance(region);
        region.querySelectorAll('[data-option-search]').forEach(function (search, index) {
            if (searches[index]) {
                search.value = searches[index];
                filterOptions(search);
            }
        });
        if (focused !== null) {
            var candidates = region.querySelectorAll('a, button, input, select, summary');
            for (var i = 0; i < candidates.length; i++) {
                if (focused(candidates[i])) {
                    candidates[i].focus({ preventScroll: true });
                    break;
                }
            }
        }
    }

    function applyRefresh(block, html) {
        var page = new window.DOMParser().parseFromString(html, 'text/html');
        block.querySelectorAll('[data-refresh-region]').forEach(function (region) {
            var fresh = page.querySelector('[data-refresh-region="' + region.getAttribute('data-refresh-region') + '"]');
            if (fresh === null || fresh.innerHTML === region.serverHtml) {
                return;
            }
            if (region.hasAttribute('data-refresh-when-idle') && inUse(region)) {
                return; // réessayé au tour suivant
            }
            replaceRegion(region, fresh.innerHTML);
        });
    }

    function startAutoRefresh(block) {
        if (block.autoRefresh || !window.fetch || !window.DOMParser) {
            return;
        }
        var url = block.getAttribute('data-auto-refresh');
        var state = block.autoRefresh = { timer: null, busy: false, stopped: false };

        function schedule(delay) {
            window.clearTimeout(state.timer);
            state.timer = window.setTimeout(tick, delay);
        }

        function tick() {
            state.timer = null;
            if (state.stopped || state.busy || document.hidden) {
                return; // onglet masqué : reprise quand il redevient visible
            }
            state.busy = true;
            window.fetch(url, { credentials: 'same-origin', cache: 'no-store', redirect: 'manual', headers: { Accept: 'text/html' } })
                .then(function (response) {
                    if (response.type === 'opaqueredirect') {
                        // Session expirée ou fermée : la page rechargée mène à la connexion, avec son message.
                        state.stopped = true;
                        window.location.reload();
                        return null;
                    }
                    if (response.status >= 400 && response.status < 500) {
                        state.stopped = true;
                        return null;
                    }
                    return response.ok ? response.text() : null;
                })
                .then(function (html) {
                    if (html !== null) {
                        applyRefresh(block, html);
                    }
                })
                .catch(function () {
                    // Réseau coupé, réponse illisible : nouvel essai au tour suivant.
                })
                .then(function () {
                    state.busy = false;
                    if (!state.stopped && !document.hidden) {
                        schedule(REFRESH_DELAY);
                    }
                });
        }

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && !state.stopped && !state.busy && state.timer === null) {
                schedule(0);
            }
        });

        schedule(REFRESH_DELAY);
    }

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
        captureRegions(document);
        refreshThemeToggles();
        enhance(document);
        document.querySelectorAll('[data-auto-refresh]').forEach(startAutoRefresh);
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
