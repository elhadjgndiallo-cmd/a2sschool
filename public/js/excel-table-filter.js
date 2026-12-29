/**
 * Filtres de colonnes type Excel (liste à cocher, recherche, tri).
 * Usage : <table data-excel-filter> et <th data-excel-filter="prenom">
 * Valeurs : data-prenom / data-nom / data-matricule sur chaque <tr>
 */
(function () {
    'use strict';

    const EMPTY_LABEL = '(Vides)';

    function normalize(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .trim();
    }

    function cellText(row, key, colIndex) {
        const fromData = row.getAttribute('data-' + key);
        if (fromData !== null) {
            return fromData.trim();
        }
        const cell = row.children[colIndex];
        if (!cell) {
            return '';
        }
        const clone = cell.cloneNode(true);
        clone.querySelectorAll('input, select, textarea, button').forEach(function (el) {
            el.remove();
        });
        return clone.textContent.replace(/\s+/g, ' ').trim();
    }

    function uniqueSorted(values) {
        const map = new Map();
        values.forEach(function (value) {
            const key = value === '' ? '' : value;
            if (!map.has(key)) {
                map.set(key, value);
            }
        });
        return Array.from(map.values()).sort(function (a, b) {
            if (a === '') return -1;
            if (b === '') return 1;
            return a.localeCompare(b, 'fr', { sensitivity: 'base' });
        });
    }

    function closePanel() {
        document.querySelectorAll('.excel-filter-panel').forEach(function (el) {
            el.remove();
        });
        document.querySelectorAll('.excel-filter-btn[aria-expanded="true"]').forEach(function (btn) {
            btn.setAttribute('aria-expanded', 'false');
        });
    }

    function positionPanel(panel, button) {
        const rect = button.getBoundingClientRect();
        const nav = document.querySelector('.top-navbar, .navbar.fixed-top');
        const navBottom = nav ? nav.getBoundingClientRect().bottom : 56;
        const width = panel.offsetWidth;
        let left = rect.left;
        let top = Math.max(navBottom + 4, rect.bottom + 4);

        if (left + width > window.innerWidth - 8) {
            left = Math.max(8, window.innerWidth - width - 8);
        }
        if (left < 8) {
            left = 8;
        }

        const maxHeight = Math.max(180, window.innerHeight - top - 8);
        panel.style.maxHeight = maxHeight + 'px';
        panel.style.left = left + 'px';
        panel.style.top = top + 'px';
    }

    function initTable(table) {
        if (table.dataset.excelFilterReady === '1') {
            return;
        }
        table.dataset.excelFilterReady = '1';

        const headerRow = table.querySelector('thead tr');
        const tbody = table.querySelector('tbody');
        if (!headerRow || !tbody) {
            return;
        }

        const columns = Array.from(headerRow.querySelectorAll('th[data-excel-filter]')).map(function (th) {
            return {
                key: th.getAttribute('data-excel-filter'),
                th: th,
                index: Array.prototype.indexOf.call(headerRow.children, th),
            };
        }).filter(function (col) {
            return !!col.key;
        });

        if (!columns.length) {
            return;
        }

        const filters = {};
        columns.forEach(function (col) {
            filters[col.key] = null;
        });

        const countEl = injectCount(table);

        function rows() {
            return Array.from(tbody.querySelectorAll('tr'));
        }

        function applyFilters() {
            const allRows = rows();
            let visible = 0;

            allRows.forEach(function (row) {
                let show = true;
                columns.forEach(function (col) {
                    const selected = filters[col.key];
                    if (!selected) {
                        return;
                    }
                    const value = cellText(row, col.key, col.index);
                    if (!selected.has(value)) {
                        show = false;
                    }
                });
                row.classList.toggle('excel-filter-hidden', !show);
                if (show) {
                    visible += 1;
                }
            });

            columns.forEach(function (col) {
                const btn = col.th.querySelector('.excel-filter-btn');
                if (btn) {
                    btn.classList.toggle('active', filters[col.key] !== null);
                }
            });

            if (countEl) {
                const total = allRows.length;
                if (visible < total) {
                    countEl.textContent = visible + ' / ' + total + ' élèves';
                    countEl.classList.remove('d-none', 'text-muted');
                    countEl.classList.add('badge', 'bg-warning', 'text-dark');
                } else {
                    countEl.textContent = total + ' élèves';
                    countEl.classList.add('d-none');
                    countEl.classList.remove('badge', 'bg-warning', 'text-dark');
                }
            }
        }

        function sortBy(col, dir) {
            const sorted = rows().sort(function (a, b) {
                const va = cellText(a, col.key, col.index);
                const vb = cellText(b, col.key, col.index);
                const cmp = va.localeCompare(vb, 'fr', { numeric: true, sensitivity: 'base' });
                return dir === 'desc' ? -cmp : cmp;
            });
            sorted.forEach(function (row) {
                tbody.appendChild(row);
            });
        }

        function valuesForColumn(col) {
            return rows()
                .filter(function (row) {
                    return columns.every(function (other) {
                        if (other.key === col.key || !filters[other.key]) {
                            return true;
                        }
                        return filters[other.key].has(cellText(row, other.key, other.index));
                    });
                })
                .map(function (row) {
                    return cellText(row, col.key, col.index);
                });
        }

        function openPanel(col, button) {
            closePanel();
            button.setAttribute('aria-expanded', 'true');

            const currentValues = uniqueSorted(valuesForColumn(col));
            const selected = filters[col.key]
                ? new Set(filters[col.key])
                : new Set(currentValues);

            const panel = document.createElement('div');
            panel.className = 'excel-filter-panel';
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-label', 'Filtrer ' + col.key);

            const sortWrap = document.createElement('div');
            sortWrap.className = 'excel-filter-sort';
            sortWrap.innerHTML =
                '<button type="button" data-sort="asc"><i class="fas fa-sort-alpha-down"></i> Trier de A à Z</button>' +
                '<button type="button" data-sort="desc"><i class="fas fa-sort-alpha-up"></i> Trier de Z à A</button>';
            panel.appendChild(sortWrap);

            const searchWrap = document.createElement('div');
            searchWrap.className = 'excel-filter-search';
            searchWrap.innerHTML = '<input type="search" placeholder="Rechercher..." autocomplete="off">';
            panel.appendChild(searchWrap);

            const list = document.createElement('div');
            list.className = 'excel-filter-list';

            const selectAllLabel = document.createElement('label');
            const selectAll = document.createElement('input');
            selectAll.type = 'checkbox';
            selectAll.className = 'excel-filter-select-all';
            selectAllLabel.appendChild(selectAll);
            selectAllLabel.appendChild(document.createTextNode(' (Sélectionner tout)'));
            list.appendChild(selectAllLabel);

            if (!currentValues.length) {
                const empty = document.createElement('div');
                empty.className = 'excel-filter-empty';
                empty.textContent = 'Aucune valeur';
                list.appendChild(empty);
            }

            currentValues.forEach(function (value) {
                const label = document.createElement('label');
                label.dataset.value = value;
                label.dataset.norm = normalize(value);
                const cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.checked = selected.has(value);
                cb.dataset.value = value;
                const span = document.createElement('span');
                span.className = 'excel-filter-value';
                span.textContent = value === '' ? EMPTY_LABEL : value;
                label.appendChild(cb);
                label.appendChild(span);
                list.appendChild(label);
            });
            panel.appendChild(list);

            const actions = document.createElement('div');
            actions.className = 'excel-filter-actions';
            actions.innerHTML =
                '<button type="button" class="excel-filter-clear">Effacer</button>' +
                '<button type="button" class="excel-filter-ok">OK</button>';
            panel.appendChild(actions);

            document.body.appendChild(panel);
            positionPanel(panel, button);

            const searchInput = panel.querySelector('input[type="search"]');
            const itemLabels = Array.from(list.querySelectorAll('label[data-value]'));

            function visibleItemChecks() {
                return itemLabels
                    .filter(function (lab) { return !lab.classList.contains('hidden'); })
                    .map(function (lab) { return lab.querySelector('input[type="checkbox"]'); });
            }

            function syncSelectAll() {
                const checks = visibleItemChecks();
                const checked = checks.filter(function (cb) { return cb.checked; });
                selectAll.checked = checks.length > 0 && checked.length === checks.length;
                selectAll.indeterminate = checked.length > 0 && checked.length < checks.length;
            }

            function collectedSelection() {
                const set = new Set();
                itemLabels.forEach(function (lab) {
                    const cb = lab.querySelector('input[type="checkbox"]');
                    if (cb.checked) {
                        set.add(cb.dataset.value);
                    }
                });
                return set;
            }

            function applyAndClose() {
                const set = collectedSelection();
                const allCurrent = new Set(currentValues);
                const isAll = set.size === allCurrent.size && currentValues.every(function (v) {
                    return set.has(v);
                });
                filters[col.key] = isAll ? null : set;
                applyFilters();
                closePanel();
            }

            searchInput.addEventListener('input', function () {
                const q = normalize(searchInput.value);
                itemLabels.forEach(function (lab) {
                    lab.classList.toggle('hidden', q !== '' && lab.dataset.norm.indexOf(q) === -1);
                });
                syncSelectAll();
            });

            selectAll.addEventListener('change', function () {
                visibleItemChecks().forEach(function (cb) {
                    cb.checked = selectAll.checked;
                });
            });

            list.addEventListener('change', function (e) {
                if (e.target.matches('input[type="checkbox"]:not(.excel-filter-select-all)')) {
                    syncSelectAll();
                }
            });

            sortWrap.addEventListener('click', function (e) {
                const btn = e.target.closest('[data-sort]');
                if (!btn) {
                    return;
                }
                sortBy(col, btn.getAttribute('data-sort'));
                closePanel();
            });

            panel.querySelector('.excel-filter-clear').addEventListener('click', function () {
                filters[col.key] = null;
                applyFilters();
                closePanel();
            });

            panel.querySelector('.excel-filter-ok').addEventListener('click', applyAndClose);

            searchInput.focus();
            syncSelectAll();
        }

        columns.forEach(function (col) {
            const inner = document.createElement('span');
            inner.className = 'excel-filter-th-inner';
            const label = document.createElement('span');
            label.className = 'excel-filter-label';
            label.textContent = col.th.textContent.trim();
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'excel-filter-btn';
            btn.setAttribute('aria-label', 'Filtrer ' + label.textContent);
            btn.setAttribute('title', 'Filtrer comme dans Excel');
            btn.setAttribute('aria-expanded', 'false');
            btn.innerHTML = '<i class="fas fa-filter"></i>';
            col.th.textContent = '';
            inner.appendChild(label);
            inner.appendChild(btn);
            col.th.appendChild(inner);

            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (btn.getAttribute('aria-expanded') === 'true') {
                    closePanel();
                    return;
                }
                openPanel(col, btn);
            });
        });

        applyFilters();
    }

    function injectCount(table) {
        const card = table.closest('.card');
        const header = card ? card.querySelector('.card-header h5') : null;
        if (!header) {
            return null;
        }
        let count = header.querySelector('.excel-filter-count');
        if (!count) {
            count = document.createElement('span');
            count.className = 'excel-filter-count d-none ms-2';
            header.appendChild(count);
        }
        return count;
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.excel-filter-panel') && !e.target.closest('.excel-filter-btn')) {
            closePanel();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closePanel();
        }
    });

    window.addEventListener('resize', closePanel);
    window.addEventListener('scroll', function (e) {
        if (e.target && e.target.closest && e.target.closest('.excel-filter-panel')) {
            return;
        }
        closePanel();
    }, true);

    function boot() {
        document.querySelectorAll('table[data-excel-filter]').forEach(initTable);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
