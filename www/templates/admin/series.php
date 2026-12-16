<?php
// templates/admin/series.php

$items = $items ?? [];
$query = $query ?? '';
$page = (int) ($page ?? 1);
$total = (int) ($total ?? 0);
$total_pages = (int) ($total_pages ?? 1);
$series_count = (int) ($series_count ?? 0);
$links_count = (int) ($links_count ?? 0);
$csrf_token = $csrf_token ?? '';
$message = $message ?? '';
$message_type = $message_type ?? '';
$suggest = !empty($suggest);
$threshold = (int) ($threshold ?? 80);
$groups = $groups ?? [];
$truncated = !empty($truncated);

// Админка всегда лежит в <base>/admin/, поэтому два dirname дают корень сайта.
$basePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/');
?>
<h1 class="mb-4">
    <i class="fas fa-layer-group me-2 text-primary"></i>
    <?php echo __('admin_series_title'); ?>
</h1>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($message_type ?: 'info'); ?> alert-dismissible fade show">
        <i class="fas fa-<?php echo 'success' === $message_type ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="row mb-4">
    <div class="col-md-6">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-primary" id="seriesStatCount" data-count="<?php echo (int) $series_count; ?>"><?php echo number_format($series_count); ?></h2>
                <p class="text-muted mb-0"><?php echo __('admin_series_stat_count'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-info" id="seriesStatLinks" data-count="<?php echo (int) $links_count; ?>"><?php echo number_format($links_count); ?></h2>
                <p class="text-muted mb-0"><?php echo __('admin_series_stat_links'); ?></p>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header d-flex flex-wrap gap-2 align-items-center">
        <span class="me-auto"><i class="fas fa-tools me-2"></i><?php echo __('admin_series_tools'); ?></span>
        <form method="post" action="?action=series_rebuild" class="m-0"
              onsubmit="return confirm('<?php echo htmlspecialchars(__('admin_series_rebuild_confirm'), ENT_QUOTES); ?>');">
            <input type="hidden" name="action" value="series_rebuild">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <button type="submit" class="btn btn-warning">
                <i class="fas fa-sync-alt me-1"></i><?php echo __('admin_series_rebuild'); ?>
            </button>
        </form>
        <form method="post" action="?action=series_prune" class="m-0"
              onsubmit="return confirm('<?php echo htmlspecialchars(__('admin_series_prune_confirm'), ENT_QUOTES); ?>');">
            <input type="hidden" name="action" value="series_prune">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <button type="submit" class="btn btn-outline-danger">
                <i class="fas fa-broom me-1"></i><?php echo __('admin_series_prune'); ?>
            </button>
        </form>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-0"><?php echo __('admin_series_rebuild_hint'); ?></p>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header">
        <i class="fas fa-code-branch me-2"></i><?php echo __('admin_series_merge'); ?>
    </div>
    <div class="card-body">
        <form method="post" action="?action=series_merge" class="row g-3 align-items-end"
              onsubmit="return confirm('<?php echo htmlspecialchars(__('admin_series_merge_confirm'), ENT_QUOTES); ?>');">
            <input type="hidden" name="action" value="series_merge">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <div class="col-md-3">
                <label class="form-label"><?php echo __('admin_series_merge_target'); ?></label>
                <input type="number" name="target_id" id="seriesTargetId" class="form-control" min="1" required>
            </div>
            <div class="col-md-6">
                <label class="form-label"><?php echo __('admin_series_merge_sources'); ?></label>
                <input type="text" name="source_ids" id="seriesSourceIds" class="form-control"
                       placeholder="1, 2, 3">
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-danger w-100">
                    <i class="fas fa-compress-arrows-alt me-1"></i><?php echo __('admin_series_merge'); ?>
                </button>
            </div>
        </form>
        <p class="text-muted small mb-0 mt-2"><?php echo __('admin_series_merge_hint'); ?></p>
    </div>
</div>

<!-- Настройки дедупликации серий -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-light">
        <h6 class="mb-0"><i class="fas fa-sliders-h me-2"></i><?php echo __('admin_series_settings'); ?></h6>
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label"><?php echo __('admin_series_suggest_threshold'); ?></label>
                <div class="d-flex align-items-center">
                    <input type="range" class="form-range" id="thresholdRange"
                           min="50" max="99" step="1" value="<?php echo (int) $threshold; ?>">
                    <span class="ms-3 fw-bold" id="thresholdValue"><?php echo (int) $threshold; ?>%</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label">&nbsp;</label>
                <button type="button" class="btn btn-warning w-100" id="scanSimilarBtn">
                    <i class="fas fa-search-plus me-2"></i><?php echo __('admin_series_suggest_btn'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Результаты подбора похожих серий -->
<div class="card shadow-sm mb-4">
    <div class="card-header d-flex flex-wrap gap-2 align-items-center">
        <span class="me-auto"><i class="fas fa-search-plus me-2"></i><?php echo __('admin_series_suggest_title'); ?></span>
        <span class="badge bg-secondary" id="suggestBadge" style="display:none;">0</span>
    </div>
    <div class="card-body">
        <p class="text-muted small mb-3"><?php echo __('admin_series_suggest_intro'); ?></p>

        <div id="suggestTruncated" class="alert alert-warning py-2 small mb-3" style="display:none;">
            <i class="fas fa-hourglass-half me-1"></i><?php echo __('admin_series_suggest_truncated'); ?>
        </div>

        <div id="suggestResults">
            <div class="text-muted"><i class="fas fa-info-circle me-1"></i><?php echo __('admin_series_suggest_prompt'); ?></div>
        </div>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header">
        <i class="fas fa-image me-2"></i><?php echo __('admin_series_cover_title'); ?>
    </div>
    <div class="card-body">
        <form method="post" action="?action=series_cover_set" class="row g-3 align-items-end">
            <input type="hidden" name="action" value="series_cover_set">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <div class="col-md-3">
                <label class="form-label"><?php echo __('admin_series_cover_series_id'); ?></label>
                <input type="number" name="series_id" class="form-control" min="1" required>
            </div>
            <div class="col-md-4">
                <label class="form-label"><?php echo __('admin_series_cover_book_id'); ?></label>
                <input type="number" name="book_id" class="form-control" min="0"
                       placeholder="0 = <?php echo htmlspecialchars(__('admin_series_cover_clear')); ?>">
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100">
                    <i class="fas fa-save me-1"></i><?php echo __('admin_series_cover_btn'); ?>
                </button>
            </div>
        </form>
        <p class="text-muted small mb-0 mt-2"><?php echo __('admin_series_cover_hint'); ?></p>
    </div>
</div>

<form class="row g-2 mb-3" method="get" action="index.php">
    <input type="hidden" name="action" value="series">
    <div class="col-auto flex-grow-1">
        <input type="text" name="q" class="form-control" value="<?php echo htmlspecialchars($query, ENT_QUOTES, 'UTF-8'); ?>"
               placeholder="<?php echo htmlspecialchars(__('admin_series_search_placeholder')); ?>">
    </div>
    <div class="col-auto">
        <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i></button>
    </div>
</form>

<div class="table-responsive">
    <table class="table table-sm table-hover align-middle">
        <thead class="table-light">
            <tr>
                <th style="width:70px">ID</th>
                <th><?php echo __('admin_series_col_name'); ?></th>
                <th style="width:110px" class="text-end"><?php echo __('admin_series_col_books'); ?></th>
                <th style="width:220px"></th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($items)): ?>
                <tr><td colspan="4" class="text-center text-muted py-4"><?php echo __('series_empty'); ?></td></tr>
            <?php else: foreach ($items as $s):
                $sid = (int) $s['id']; ?>
                <tr>
                    <td><span class="text-muted">#<?php echo $sid; ?></span></td>
                    <td><?php echo htmlspecialchars($s['name']); ?></td>
                    <td class="text-end"><?php echo number_format((int) $s['books_count']); ?></td>
                    <td class="text-end">
                        <button type="button" class="btn btn-sm btn-outline-secondary js-pick-target"
                                data-id="<?php echo $sid; ?>" title="<?php echo htmlspecialchars(__('admin_series_set_target'), ENT_QUOTES); ?>">
                            <i class="fas fa-bullseye"></i>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary js-add-source"
                                data-id="<?php echo $sid; ?>" title="<?php echo htmlspecialchars(__('admin_series_add_source'), ENT_QUOTES); ?>">
                            <i class="fas fa-plus"></i>
                        </button>
                        <a class="btn btn-sm btn-outline-primary"
                           href="<?php echo $basePath; ?>/series.php?id=<?php echo $sid; ?>" target="_blank">
                            <i class="fas fa-external-link-alt"></i>
                        </a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ('' === $query && $total_pages > 1): ?>
<nav>
    <ul class="pagination justify-content-center flex-wrap">
        <?php for ($p = 1; $p <= $total_pages; ++$p):
            if ($total_pages > 14 && $p > 3 && $p < $total_pages - 2 && abs($p - $page) > 1) {
                if (4 === $p || $total_pages - 3 === $p) {
                    echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
                }
                continue;
            } ?>
            <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                <a class="page-link" href="?action=series&page=<?php echo $p; ?>"><?php echo $p; ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>

<script>
// ============================================================
// Похожие серии: AJAX-подбор и слияние (без перезагрузки страницы)
// ============================================================
(function () {
    var CSRF = <?php echo json_encode($csrf_token); ?>;
    var AJAX_URL = 'ajax/series_search.php';
    var BASE = <?php echo json_encode($basePath); ?>;
    var LANG = {
        empty: <?php echo json_encode(__('admin_series_suggest_empty')); ?>,
        done: <?php echo json_encode(__('admin_series_suggest_done')); ?>,
        error: <?php echo json_encode(__('admin_series_suggest_error')); ?>,
        scanning: <?php echo json_encode(__('admin_series_suggest_scanning')); ?>,
        merge: <?php echo json_encode(__('admin_series_suggest_merge')); ?>,
        mergeConfirm: <?php echo json_encode(__('admin_series_suggest_merge_confirm')); ?>,
        books: <?php echo json_encode(__('admin_series_col_books')); ?>,
        sim: <?php echo json_encode(__('admin_series_suggest_sim')); ?>,
        main: <?php echo json_encode(__('admin_series_suggest_main')); ?>,
        groupHint: <?php echo json_encode(__('admin_series_group_hint')); ?>,
        mergeSelected: <?php echo json_encode(__('admin_series_merge_selected')); ?>,
        selectAll: <?php echo json_encode(__('select_all')); ?>,
        deselectAll: <?php echo json_encode(__('deselect_all')); ?>,
        chooseMain: <?php echo json_encode(__('admin_series_choose_main')); ?>,
        chooseOne: <?php echo json_encode(__('admin_series_choose_at_least_one')); ?>,
        mergeSelectedConfirm: <?php echo json_encode(__('admin_series_merge_selected_confirm')); ?>,
        seriesUrl: BASE + '/series.php?id='
    };

    var range = document.getElementById('thresholdRange');
    var rangeVal = document.getElementById('thresholdValue');
    var scanBtn = document.getElementById('scanSimilarBtn');
    var results = document.getElementById('suggestResults');
    var badge = document.getElementById('suggestBadge');
    var truncWarn = document.getElementById('suggestTruncated');

    if (range && rangeVal) {
        range.addEventListener('input', function () {
            rangeVal.textContent = this.value + '%';
        });
    }

    function fmtNum(n) {
        try { return n.toLocaleString('ru-RU'); } catch (e) { return String(n); }
    }

    function groupUrl(id) { return LANG.seriesUrl + id; }

    function buildGroupCard(g, idx) {
        var card = document.createElement('div');
        card.className = 'card shadow-sm mb-2 suggest-group-card';
        var groupId = 'sg-' + idx;

        // Участники: главная серия (по умолчанию цель) + остальные.
        var members = [{
            id: g.main.id, name: g.main.name, books: g.main.books, similarity: 1, isMain: true
        }].concat(g.others.map(function (o) {
            return { id: o.id, name: o.name, books: o.books, similarity: o.similarity || 0, isMain: false };
        }));

        var rowsHtml = members.map(function (m, mi) {
            var radioId = 'main-' + groupId + '-' + mi;
            return '<div class="member-row d-flex align-items-center py-1' + (m.isMain ? ' bg-light' : '')
                + '" data-id="' + m.id + '" data-books="' + m.books + '">'
                + '<div class="form-check me-2" title="' + escapeHtml(LANG.main) + '">'
                +   '<input class="form-check-input group-main-radio" type="radio" name="main-' + groupId + '"'
                +     ' id="' + radioId + '" value="' + m.id + '" data-group="' + groupId + '"'
                +     (m.isMain ? ' checked' : '') + '>'
                + '</div>'
                + '<div class="form-check me-2" title="' + escapeHtml(LANG.mergeSelected) + '">'
                +   '<input class="form-check-input group-source-checkbox" type="checkbox" value="' + m.id + '"'
                +     ' data-group="' + groupId + '" data-books="' + m.books + '"' + (m.isMain ? ' disabled' : '') + '>'
                + '</div>'
                + '<label for="' + radioId + '" class="mb-0 flex-grow-1" style="cursor:pointer;">'
                +   '<span class="' + (m.isMain ? 'text-primary fw-bold' : '') + '">'
                +     '<a href="' + groupUrl(m.id) + '" target="_blank" class="text-decoration-none">'
                +       escapeHtml(m.name) + '</a>'
                +   '</span>'
                +   '<span class="badge bg-secondary ms-1">' + m.books + '</span>'
                +   (!m.isMain ? '<span class="badge bg-light text-dark ms-1">'
                +       Math.round((m.similarity || 0) * 100) + '%</span>' : '')
                +   (m.isMain ? '<span class="badge bg-primary ms-1">' + escapeHtml(LANG.main) + '</span>' : '')
                + '</label>'
                + '</div>';
        }).join('');

        card.innerHTML =
            '<div class="card-header bg-light d-flex justify-content-between align-items-center py-1">'
            +   '<span class="small text-muted">#' + (idx + 1) + '</span>'
            +   '<span class="small">'
            +     '<span class="text-muted">' + LANG.books + ':</span> <strong class="js-group-total">'
            +       g.total_books + '</strong>'
            +     '<span class="text-muted ms-2">' + LANG.sim + ' '
            +       Math.round((g.min_similarity || 0) * 100) + '%</span>'
            +   '</span>'
            + '</div>'
            + '<div class="card-body py-2">'
            +   '<div class="small text-muted mb-1"><i class="fas fa-info-circle me-1"></i>' + LANG.groupHint + '</div>'
            +   rowsHtml
            +   '<div class="mt-2">'
            +     '<button type="button" class="btn btn-sm btn-success js-merge-group">'
            +       '<i class="fas fa-compress-arrows-alt me-1"></i>' + LANG.mergeSelected + '</button>'
            +     '<button type="button" class="btn btn-sm btn-outline-secondary js-select-all ms-1">'
            +       LANG.selectAll + '</button>'
            +     '<button type="button" class="btn btn-sm btn-outline-secondary js-deselect-all ms-1">'
            +       LANG.deselectAll + '</button>'
            +   '</div>'
            + '</div>';

        attachGroupHandlers(card, groupId);

        return card;
    }

    // Переключение «основной» серии: снимаем флажок с выбранной цели
    // и подсвечиваем её строку.
    function updateMainRow(card, mainId) {
        card.querySelectorAll('.group-source-checkbox').forEach(function (cb) {
            var isMain = (parseInt(cb.value, 10) === mainId);
            cb.disabled = isMain;
            if (isMain) cb.checked = false;
        });
        card.querySelectorAll('.member-row').forEach(function (row) {
            row.classList.toggle('bg-light', (parseInt(row.dataset.id, 10) === mainId));
        });
    }

    function refreshGroupTotal(card) {
        var t = 0;
        card.querySelectorAll('.member-row').forEach(function (row) {
            t += parseInt(row.dataset.books, 10) || 0;
        });
        var el = card.querySelector('.js-group-total');
        if (el) el.textContent = t;
    }

    function attachGroupHandlers(card, groupId) {
        card.querySelectorAll('.group-main-radio').forEach(function (radio) {
            radio.addEventListener('change', function () {
                updateMainRow(card, parseInt(this.value, 10));
            });
        });

        card.querySelector('.js-select-all')?.addEventListener('click', function () {
            var mainRadio = card.querySelector('.group-main-radio:checked');
            var mainId = mainRadio ? parseInt(mainRadio.value, 10) : 0;
            card.querySelectorAll('.group-source-checkbox').forEach(function (cb) {
                if (parseInt(cb.value, 10) !== mainId) cb.checked = true;
            });
        });

        card.querySelector('.js-deselect-all')?.addEventListener('click', function () {
            card.querySelectorAll('.group-source-checkbox').forEach(function (cb) { cb.checked = false; });
        });

        card.querySelector('.js-merge-group')?.addEventListener('click', function () {
            mergeGroup(card);
        });
    }

    function renderGroups(groups) {
        results.innerHTML = '';
        if (!groups.length) {
            results.innerHTML = '<div class="text-muted"><i class="fas fa-check-circle text-success me-1"></i>'
                + LANG.empty + '</div>';
            updateBadge();
            return;
        }
        var frag = document.createDocumentFragment();
        groups.forEach(function (g, idx) { frag.appendChild(buildGroupCard(g, idx)); });
        results.appendChild(frag);
        updateBadge();
    }

    function updateBadge() {
        var n = results.querySelectorAll('.suggest-group-card').length;
        if (badge) {
            badge.textContent = n;
            badge.style.display = n > 0 ? '' : 'none';
        }

        return n;
    }

    async function mergeGroup(card) {
        var mainRadio = card.querySelector('.group-main-radio:checked');
        if (!mainRadio) {
            showNotification(LANG.chooseMain, 'warning');
            return;
        }
        var targetId = parseInt(mainRadio.value, 10);

        var checked = Array.prototype.slice.call(card.querySelectorAll('.group-source-checkbox:checked'));
        var sourceIds = [];
        checked.forEach(function (cb) {
            var id = parseInt(cb.value, 10);
            if (id && id !== targetId) sourceIds.push(id);
        });
        if (sourceIds.length === 0) {
            showNotification(LANG.chooseOne, 'warning');
            return;
        }

        if (!confirm(LANG.mergeSelectedConfirm)) return;

        var btn = card.querySelector('.js-merge-group');
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>…';

        try {
            var fd = new URLSearchParams();
            fd.append('action', 'merge');
            fd.append('csrf_token', CSRF);
            fd.append('target_id', targetId);
            sourceIds.forEach(function (id) { fd.append('source_ids[]', id); });

            var resp = await fetch(AJAX_URL, { method: 'POST', body: fd });
            var data = await resp.json();
            if (!data.success) throw new Error(data.message || 'Error');

            showNotification(data.message, 'success');

            // Убираем только объединённые серии — остальные участники остаются,
            // чтобы можно было продолжить работу без повторного поиска.
            checked.forEach(function (cb) {
                var row = cb.closest('.member-row');
                if (row) row.remove();
            });

            // Обновляем счётчик серий (слияние уменьшает их число).
            var sc = document.getElementById('seriesStatCount');
            if (sc) {
                var cnt = (parseInt(sc.dataset.count, 10) || 0) - (data.merged || 0);
                cnt = Math.max(0, cnt);
                sc.dataset.count = cnt;
                sc.textContent = fmtNum(cnt);
            }

            // Если присоединяемых серий в группе не осталось — группа без изменений.
            if (card.querySelectorAll('.group-source-checkbox:not([disabled])').length === 0) {
                card.remove();
            } else {
                refreshGroupTotal(card);
                btn.disabled = false;
                btn.innerHTML = orig;
            }

            if (updateBadge() === 0) {
                results.innerHTML = '<div class="text-muted"><i class="fas fa-check-circle text-success me-1"></i>'
                    + LANG.done + '</div>';
            }
        } catch (err) {
            showNotification(LANG.error + ': ' + err.message, 'error');
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    }

    if (scanBtn) {
        scanBtn.addEventListener('click', async function () {
            var btn = this;
            var orig = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + LANG.scanning;

            if (truncWarn) truncWarn.style.display = 'none';
            results.innerHTML = '<div class="text-center text-muted py-4">'
                + '<div class="spinner-border text-warning" role="status"></div>'
                + '<div class="mt-2">' + LANG.scanning + '</div></div>';

            try {
                var threshold = parseInt(range.value, 10) / 100;
                var url = new URL(AJAX_URL, location.href);
                url.searchParams.set('action', 'suggest');
                url.searchParams.set('threshold', threshold);
                url.searchParams.set('max', '100');

                var resp = await fetch(url.toString());
                var data = await resp.json();
                if (!data.success) throw new Error(data.message || 'Error');

                renderGroups(data.groups || []);
                if (data.truncated && truncWarn) truncWarn.style.display = '';
            } catch (err) {
                results.innerHTML = '<div class="alert alert-danger mb-0">' + LANG.error
                    + ': ' + escapeHtml(err.message) + '</div>';
            } finally {
                btn.disabled = false;
                btn.innerHTML = orig;
            }
        });
    }
})();
</script>

<script>
(function () {
    var target = document.getElementById('seriesTargetId');
    var sources = document.getElementById('seriesSourceIds');
    if (!target || !sources) return;

    function currentSources() {
        return sources.value.split(',').map(function (v) { return v.trim(); }).filter(Boolean);
    }

    document.querySelectorAll('.js-pick-target').forEach(function (btn) {
        btn.addEventListener('click', function () { target.value = btn.dataset.id; });
    });
    document.querySelectorAll('.js-add-source').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var list = currentSources();
            if (list.indexOf(btn.dataset.id) === -1) {
                list.push(btn.dataset.id);
            }
            sources.value = list.join(', ');
        });
    });
})();
</script>
