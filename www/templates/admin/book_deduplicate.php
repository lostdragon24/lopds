<?php
// templates/admin/book_deduplicate.php
$stats      = $stats      ?? [];
$history    = $history    ?? [];
$csrf_token = $csrf_token ?? '';
$threshold  = $threshold  ?? 85;
?>
<h1 class="mb-4">
    <i class="fas fa-clone me-2 text-primary"></i>
    <?php echo __('book_deduplicate_title'); ?>
</h1>

<!-- Статистика -->
<div class="row mb-4">
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-primary" id="totalBooks"><?php echo number_format($stats['total_books'] ?? 0); ?></h2>
                <p class="text-muted mb-0"><?php echo __('stats_total_books'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-warning" id="exactCount">0</h2>
                <p class="text-muted mb-0"><?php echo __('book_dedup_exact_groups'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-success" id="deletedCount">0</h2>
                <p class="text-muted mb-0"><?php echo __('book_dedup_deleted'); ?></p>
            </div>
        </div>
    </div>
</div>

<!-- Настройки -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-light">
        <h6 class="mb-0"><i class="fas fa-sliders-h me-2"></i><?php echo __('book_dedup_settings'); ?></h6>
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label"><?php echo __('book_dedup_threshold'); ?></label>
                <div class="d-flex align-items-center">
                    <input type="range" class="form-range" id="thresholdRange"
                           min="50" max="99" step="1" value="<?php echo $threshold; ?>">
                    <span class="ms-3 fw-bold" id="thresholdValue"><?php echo $threshold; ?>%</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label">&nbsp;</label>
                <button type="button" class="btn btn-primary w-100" id="scanExactBtn">
                    <i class="fas fa-search me-2"></i><?php echo __('book_dedup_find_exact'); ?>
                </button>
            </div>
            <div class="col-md-4">
                <label class="form-label">&nbsp;</label>
                <button type="button" class="btn btn-warning w-100" id="scanSimilarBtn">
                    <i class="fas fa-search-plus me-2"></i><?php echo __('book_dedup_find_similar'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Вкладки -->
<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item" role="presentation">
        <button type="button" class="nav-link active" data-bs-toggle="tab"
                data-bs-target="#exactPane" role="tab">
            <i class="fas fa-equals me-2"></i><?php echo __('book_dedup_tab_exact'); ?>
            <span class="badge bg-secondary ms-1" id="exactBadge">0</span>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button type="button" class="nav-link" data-bs-toggle="tab"
                data-bs-target="#similarPane" role="tab">
            <i class="fas fa-not-equal me-2"></i><?php echo __('book_dedup_tab_similar'); ?>
            <span class="badge bg-secondary ms-1" id="similarBadge">0</span>
        </button>
    </li>
</ul>

<div class="tab-content">
    <!-- Точные -->
    <div class="tab-pane fade show active" id="exactPane" role="tabpanel">
        <div class="d-flex justify-content-between align-items-center mb-3"
             id="exactControls" style="display:none;">
            <div>
                <label class="mb-0">
                    <input type="checkbox" id="selectAllExactGroups">
                    <?php echo __('book_dedup_select_all'); ?>
                </label>
                <span class="text-muted ms-2">
                    <?php echo __('book_dedup_selected'); ?>
                    <span id="selectedExactCount">0</span>
                </span>
            </div>
            <button type="button" class="btn btn-danger" id="deleteSelectedExactBtn" disabled>
                <i class="fas fa-trash me-1"></i><?php echo __('book_dedup_delete_selected'); ?>
            </button>
        </div>

        <div id="exactResults">
            <div class="text-center text-muted py-5">
                <i class="fas fa-info-circle fa-3x mb-3 d-block"></i>
                <?php echo __('book_dedup_start_hint'); ?>
            </div>
        </div>

        <div id="exactSentinel" style="height:1px;"></div>
        <div class="text-center mt-3" id="exactLoader" style="display:none;">
            <div class="spinner-border text-primary" role="status"></div>
        </div>
    </div>

    <!-- Похожие -->
<div class="tab-pane fade" id="similarPane" role="tabpanel">
    <div class="d-flex justify-content-between align-items-center mb-3"
         id="similarControls" style="display:none;">
        <div>
            <span class="text-muted">
                <?php echo __('book_dedup_loaded_pairs'); ?>
                <span id="similarLoadedCount">0</span>
            </span>
        </div>
        <div>
            <button type="button" class="btn btn-outline-secondary me-2" id="applyAllSuggestedBtn"
                    title="<?php echo __('book_dedup_reset_sel_recommended'); ?>">
                <i class="fas fa-magic me-1"></i><?php echo __('book_dedup_apply_recommendations'); ?>
            </button>
        </div>
    </div>

    <div id="similarResults">
        <div class="text-center text-muted py-5">
            <i class="fas fa-info-circle fa-3x mb-3 d-block"></i>
            <?php echo __('book_dedup_start_hint'); ?>
        </div>
    </div>

    <div id="similarSentinel" style="height:1px;"></div>
    <div class="text-center mt-3" id="similarLoader" style="display:none;">
        <div class="spinner-border text-warning" role="status"></div>
    </div>
</div>




</div>

<!-- История -->
<?php if (!empty($history)) { ?>
<div class="card shadow-sm mt-4">
    <div class="card-header bg-light">
        <h6 class="mb-0"><i class="fas fa-history me-2"></i><?php echo __('book_dedup_history'); ?></h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                <tr>
                    <th><?php echo __('date'); ?></th>
                    <th>ID</th>
                    <th><?php echo __('book_title'); ?></th>
                    <th><?php echo __('book_author'); ?></th>
                    <th><?php echo __('book_format'); ?></th>
                    <th><?php echo __('book_dedup_kept_id'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($history as $h) { ?>
                    <tr>
                        <td><small><?php echo htmlspecialchars($h['date']); ?></small></td>
                        <td><code><?php echo (int) $h['id']; ?></code></td>
                        <td><?php echo htmlspecialchars(mb_substr($h['title'], 0, 60)); ?></td>
                        <td><?php echo htmlspecialchars(mb_substr($h['author'], 0, 30)); ?></td>
                        <td><span class="badge bg-secondary"><?php echo strtoupper(htmlspecialchars($h['file_type'])); ?></span></td>
                        <td><code><?php echo (int) $h['kept_id']; ?></code></td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php } ?>

<!-- Модальное окно подтверждения -->
<div class="modal fade" id="deleteConfirmModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    <?php echo __('book_dedup_delete_confirm_title'); ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p><?php echo __('book_dedup_delete_confirm_text'); ?></p>
                <div id="deletePreview" class="mb-3"></div>
                <div class="alert alert-warning mb-0">
                    <i class="fas fa-info-circle me-2"></i>
                    <?php echo __('book_dedup_delete_files_note'); ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <?php echo __('cancel'); ?>
                </button>
                <button type="button" class="btn btn-danger" id="confirmDeleteBtn">
                    <i class="fas fa-trash me-1"></i><?php echo __('delete'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
const BOOK_DEDUP_CSRF = <?php echo json_encode($csrf_token); ?>;
const DEDUP_URL = 'ajax/book_search.php';

// ============================================================
// СОСТОЯНИЕ
// ============================================================
const state = {
    exact: {
        cursor: null,
        hasMore: false,
        started: false,
        loading: false,
        totalRendered: 0,
        totalGroups: 0,
    },
    currentExactGroups: [],   // только те, что уже отрисованы
    pendingDelete: null,
};

// ============================================================
// ВСПОМОГАТЕЛЬНЫЕ
// ============================================================
async function safeJsonFetch(url, options = {}) {
    const resp = await fetch(url, options);
    const text = await resp.text();
    try { return JSON.parse(text); }
    catch (e) {
        console.error('Non-JSON response:', text.substring(0, 500));
        throw new Error(<?php echo json_encode(__('book_dedup_srv_ret_inv_resp')); ?>);
    }
}

// ============================================================
// РЕНДЕР КАРТОЧКИ КНИГИ
// ============================================================
function renderBookRow(book, opts = {}) {
    const isKeep = !!opts.isKeep;
    const sizeFormatted = formatBytes(book.file_size);
    const inArchive = book.in_archive
        ? '<span class="badge bg-secondary ms-1"><i class="fas fa-archive"></i></span>' : '';
    const border = isKeep ? 'border-success' : 'border-danger';
    const label = isKeep
        ? '<span class="badge bg-success"><?php echo __('book_dedup_keep'); ?></span>'
        : '<span class="badge bg-danger"><?php echo __('book_dedup_delete'); ?></span>';

    return `
        <div class="d-flex align-items-start p-2 mb-2 border rounded ${border}">
            <div class="me-3">
                 <img src="<?php echo $basePath; ?>/api/cover.php?id=${book.id}&thumb=1"
                     alt="" loading="lazy"
                     style="width:50px;height:75px;object-fit:cover;border-radius:4px;"
                     onerror="this.style.display='none'">
            </div>
            <div class="flex-grow-1">
                <div class="mb-1">
                    ${label}
                    <a href="<?php echo $basePath; ?>/book_detail.php?id=${book.id}" target="_blank"
                       class="fw-bold text-decoration-none ms-1">${escapeHtml(book.title)}</a>
                    ${inArchive}
                </div>
                <div class="small text-muted">
                    <i class="fas fa-user me-1"></i>${escapeHtml(book.author || '—')}
                </div>
                <div class="small text-muted">
                    <span class="badge bg-secondary">${(book.file_type || '').toUpperCase()}</span>
                    <span class="ms-2">${sizeFormatted}</span>
                    <span class="ms-2">ID: <code>${book.id}</code></span>
                </div>
            </div>
        </div>`;
}

// ============================================================
// ТОЧНЫЕ — ЗАГРУЗКА СТРАНИЦЫ
// ============================================================
async function loadExactPage(reset = false) {
    const S = state.exact;
    if (S.loading) return;
    if (!reset && !S.started) return;
    if (!reset && !S.hasMore) return;

    if (reset) {
        S.cursor = null;
        S.hasMore = true;
        S.started = true;
        S.totalRendered = 0;
        state.currentExactGroups = [];
        document.getElementById('exactResults').innerHTML = '';
        document.getElementById('exactControls').style.display = 'none';
    }

    S.loading = true;
    document.getElementById('exactLoader').style.display = 'block';

    try {
        const url = new URL(DEDUP_URL, location.href);
        url.searchParams.set('action', 'exact_page');
        url.searchParams.set('per_page', '50');
        if (S.cursor) url.searchParams.set('cursor', S.cursor);

        const data = await safeJsonFetch(url.toString());
        if (!data.success) throw new Error(data.message || 'Error');

        const groups = data.groups || [];
        S.cursor    = data.next_cursor;
        S.hasMore   = !!data.has_more;
        S.totalGroups = data.total_groups || S.totalGroups;

        // Добавляем к общему списку и рендерим только новые
        const startIdx = state.currentExactGroups.length;
        const container = document.getElementById('exactResults');
        const frag = document.createDocumentFragment();

        groups.forEach((g, i) => {
            state.currentExactGroups.push(g);
            frag.appendChild(buildExactCard(g, startIdx + i));
        });
        container.appendChild(frag);

        S.totalRendered = state.currentExactGroups.length;

        document.getElementById('exactBadge').textContent = S.totalRendered;
        document.getElementById('exactCount').textContent = S.totalRendered;
        document.getElementById('exactControls').style.display = 'flex';

        if (S.totalRendered === 0 && !S.hasMore) {
            container.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-check-circle me-2"></i>
                    <?php echo __('book_dedup_no_exact'); ?>
                </div>`;
            document.getElementById('exactControls').style.display = 'none';
        }

        // Если страница почти пустая, но есть ещё — догружаем сразу
        if (S.hasMore && groups.length < 50) {
            setTimeout(() => loadExactPage(false), 0);
        }
    } catch (err) {
        document.getElementById('exactResults').innerHTML +=
            `<div class="alert alert-danger"><?php echo __('book_dedup_error'); ?> ${escapeHtml(err.message)}</div>`;
    } finally {
        S.loading = false;
        document.getElementById('exactLoader').style.display = 'none';
    }
}

function buildExactCard(group, idx) {
    const card = document.createElement('div');
    card.className = 'card shadow-sm mb-3 exact-card';
    card.dataset.groupIdx = idx;

    const keepId = group.suggested_keep;
    const books = group.books || [];

    card.innerHTML = `
        <div class="card-header bg-light d-flex justify-content-between align-items-center">
            <div>
                <input type="checkbox" class="group-checkbox me-2" data-idx="${idx}">
                <strong>${escapeHtml(books[0]?.title || '—')}</strong>
                <span class="text-muted ms-2">— ${escapeHtml(books[0]?.author || '—')}</span>
            </div>
            <div>
                <span class="badge bg-danger me-2">${group.count} <?php echo __('book_dedup_books'); ?></span>
                <button type="button" class="btn btn-sm btn-danger delete-group-btn" data-idx="${idx}">
                    <i class="fas fa-trash me-1"></i><?php echo __('book_dedup_delete_group'); ?>
                </button>
            </div>
        </div>
        <div class="card-body">
            ${books.map(b => renderBookRow(b, { isKeep: b.id == keepId })).join('')}
        </div>`;

    card.querySelector('.delete-group-btn').addEventListener('click', () => {
        openDeleteConfirm('exact', idx);
    });
    card.querySelector('.group-checkbox').addEventListener('change', updateExactSelectionState);

    return card;
}

// ============================================================
// ТОЧНЫЕ — ПОИСК
// ============================================================
document.getElementById('scanExactBtn')?.addEventListener('click', async function () {
    const btn = this;
    btn.disabled = true;
    const original = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span><?php echo __('book_dedup_scanning'); ?>';

    try {
        await loadExactPage(true);
    } catch (err) {
        showNotification('Ошибка: ' + err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = original;
    }
});

// ============================================================
// ПОХОЖИЕ (пока без пагинации — как было)
// ============================================================
// ============================================================
// FUZZY: СОСТОЯНИЕ
// ============================================================
state.similar = {
    cursor: null,
    hasMore: false,
    started: false,
    loading: false,
    threshold: 0.85,
    totalRendered: 0,
    emptyStreak: 0,   // сколько подряд пустых страниц — защита от бесконечного цикла
};

// Пары храним по уникальному id-ключу: `${a_id}-${b_id}`
state.similarPairs = new Map(); // pairKey => pair + выбранный keepId

function pairKey(p) {
    // Нормализуем: меньший id первым — чтобы (10,20) и (20,10) были одним ключом
    const a = Math.min(p.a_id, p.b_id);
    const b = Math.max(p.a_id, p.b_id);
    return `${a}-${b}`;
}

// ============================================================
// FUZZY: ЗАГРУЗКА
// ============================================================
async function loadSimilarPage(reset = false) {
    const S = state.similar;

    if (S.loading) return;
    if (!reset && !S.started) return;
    if (!reset && !S.hasMore) return;

    if (reset) {
        S.cursor = null;
        S.hasMore = true;
        S.started = true;
        S.totalRendered = 0;
        S.emptyStreak = 0;
        state.similarPairs.clear();
        document.getElementById('similarResults').innerHTML = '';
        document.getElementById('similarControls').style.display = 'none';
    }

    S.loading = true;
    document.getElementById('similarLoader').style.display = 'block';

    try {
        const url = new URL(DEDUP_URL, location.href);
        url.searchParams.set('action', 'similar_page');
        url.searchParams.set('per_page', '20');
        url.searchParams.set('threshold', S.threshold);
        if (S.cursor) url.searchParams.set('cursor', S.cursor);

        const data = await safeJsonFetch(url.toString());
        if (!data.success) throw new Error(data.message || 'Error');

        const pairs = data.pairs || [];

        // Регистрируем пары и строим карточки
        const container = document.getElementById('similarResults');
        const frag = document.createDocumentFragment();

        let addedCount = 0;
        for (const p of pairs) {
            const key = pairKey(p);
            if (state.similarPairs.has(key)) continue;

            // recommended_keep: что предлагает алгоритм
            const recommendedKeep = p.suggested_keep || p.a_id;

            state.similarPairs.set(key, {
                pair: p,
                keepId: recommendedKeep,      // текущий выбор пользователя
                recommendedKeep,               // исходная рекомендация
            });

            frag.appendChild(buildSimilarPairCard(p, key));
            addedCount++;
        }
        container.appendChild(frag);

        S.totalRendered = state.similarPairs.size;
        S.cursor = data.next_cursor;
        S.hasMore = !!data.has_more;

        // Защита от бесконечной череды пустых страниц:
        // если 5 страниц подряд ничего не дали — тормозим автоподгрузку
        if (addedCount === 0 && S.hasMore) {
            S.emptyStreak++;
            if (S.emptyStreak >= 5) {
                console.warn('similar: 5 пустых страниц подряд, останавливаем автозагрузку');
                S.hasMore = false;
            }
        } else {
            S.emptyStreak = 0;
        }

        document.getElementById('similarBadge').textContent = S.totalRendered;
        if (S.totalRendered > 0) {
            document.getElementById('similarControls').style.display = 'flex';
            document.getElementById('similarLoadedCount').textContent = S.totalRendered;
        }

        if (S.totalRendered === 0 && !S.hasMore) {
            container.innerHTML = `
                <div class="alert alert-success">
                    <i class="fas fa-check-circle me-2"></i>
                    <?php echo __('book_dedup_no_similar'); ?>
                </div>`;
        }

        // Если страница неполная, но has_more — догружаем сразу
        if (S.hasMore && addedCount < 5) {
            setTimeout(() => loadSimilarPage(false), 100);
        }
    } catch (err) {
        document.getElementById('similarResults').innerHTML +=
            `<div class="alert alert-danger">Ошибка: ${escapeHtml(err.message)}</div>`;
    } finally {
        S.loading = false;
        document.getElementById('similarLoader').style.display = 'none';
    }
}

// ============================================================
// FUZZY: КАРТОЧКА ПАРЫ С РАДИОКНОПКАМИ
// ============================================================
function buildSimilarPairCard(pair, key) {
    const card = document.createElement('div');
    card.className = 'card shadow-sm mb-3 similar-card';
    card.dataset.pairKey = key;

    const simPercent = Math.round((pair.similarity || 0) * 100);
    const badgeColor = simPercent >= 95 ? 'bg-danger'
        : (simPercent >= 85 ? 'bg-warning' : 'bg-secondary');

    const bookA = pair.book_a;
    const bookB = pair.book_b;
    const recommended = pair.suggested_keep || pair.a_id;

    // Обе книги отрисовываем как «варианты выбора»
    card.innerHTML = `
        <div class="card-header bg-light d-flex justify-content-between align-items-center">
            <div>
                <span class="badge ${badgeColor}">${simPercent}%</span>
                <span class="text-muted ms-2"><?php echo __('book_dedup_similarity'); ?></span>
                <span class="text-muted ms-2 small recommended-hint">
                    <i class="fas fa-magic me-1"></i><?php echo __('book_dedup_recommendation'); ?> ${recommended}
                </span>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary reset-pair-btn"
                        title="<?php echo __('book_dedup_reset_recommendation'); ?>">
                    <i class="fas fa-undo"></i>
                </button>
                <button type="button" class="btn btn-sm btn-danger delete-pair-btn">
                    <i class="fas fa-trash me-1"></i><?php echo __('book_dedup_msg_del_sel_one'); ?>
                </button>
            </div>
        </div>
        <div class="card-body">
            <div class="small text-muted mb-2">
                <i class="fas fa-info-circle me-1"></i>
                <?php echo __('book_dedup_choose'); ?> <strong><?php echo __('book_dedup_which_book_to_keep'); ?></strong>. <?php echo __('book_dedup_other_one_will_be_deleted'); ?>
            </div>
            <div class="row g-2">
                ${renderChoiceOption(bookA, key, 'a', recommended === pair.a_id)}
                ${renderChoiceOption(bookB, key, 'b', recommended === pair.b_id)}
            </div>
        </div>`;

    // Обработчики
    card.querySelectorAll('input[type="radio"]').forEach(rb => {
        rb.addEventListener('change', () => {
            if (!rb.checked) return;
            const keepId = parseInt(rb.dataset.keepId, 10);
            updatePairChoice(key, keepId);
        });
    });

    card.querySelector('.reset-pair-btn').addEventListener('click', () => {
        const rec = pair.suggested_keep || pair.a_id;
        updatePairChoice(key, rec);
    });

    card.querySelector('.delete-pair-btn').addEventListener('click', () => {
        deleteSimilarPair(key, card);
    });

    return card;
}

function renderChoiceOption(book, key, side, isRecommended) {
    const sizeFormatted = formatBytes(book.file_size);
    const inArchive = book.in_archive
        ? '<span class="badge bg-secondary ms-1"><i class="fas fa-archive"></i></span>' : '';
    const recommendedBadge = isRecommended
        ? `<span class="badge bg-success ms-2"><?php echo __('book_dedup_recommend'); ?></span>` : '';

    // Уникальное имя радиогруппы на пару — чтобы группы не пересекались
    return `
        <div class="col-md-6">
            <label class="choice-option border rounded p-2 d-flex align-items-start w-100"
                   style="cursor:pointer;"
                   data-side="${side}"
                   data-book-id="${book.id}">
                <input type="radio" name="keep-${key}" value="${side}"
                       data-keep-id="${book.id}"
                       class="form-check-input me-2 mt-1"
                       ${isRecommended ? 'checked' : ''}>
                <div class="me-2">
                     <img src="<?php echo $basePath; ?>/api/cover.php?id=${book.id}&thumb=1"
                         alt="" loading="lazy"
                         style="width:40px;height:60px;object-fit:cover;border-radius:3px;"
                         onerror="this.style.display='none'">
                </div>
                <div class="flex-grow-1 small">
                    <div class="fw-bold">
                        ${escapeHtml(book.title || '—')}${recommendedBadge}
                    </div>
                    <div class="text-muted">
                        <i class="fas fa-user me-1"></i>${escapeHtml(book.author || '—')}
                    </div>
                    <div class="text-muted mt-1">
                        <span class="badge bg-secondary">${(book.file_type || '').toUpperCase()}</span>
                        <span class="ms-1">${sizeFormatted}</span>
                        <span class="ms-1">ID: <code>${book.id}</code></span>
                        ${inArchive}
                    </div>
                </div>
            </label>
        </div>`;
}

// ============================================================
// FUZZY: ОБНОВЛЕНИЕ ВЫБОРА
// ============================================================
function updatePairChoice(key, keepId) {
    const entry = state.similarPairs.get(key);
    if (!entry) return;
    entry.keepId = keepId;

    const card = document.querySelector(`.similar-card[data-pair-key="${key}"]`);
    if (!card) return;

    // Обновляем радио
    card.querySelectorAll('input[type="radio"]').forEach(rb => {
        rb.checked = (parseInt(rb.dataset.keepId, 10) === keepId);
    });

    // Визуально выделяем выбранный вариант
    card.querySelectorAll('.choice-option').forEach(opt => {
        const isChosen = parseInt(opt.dataset.bookId, 10) === keepId;
        opt.classList.toggle('border-success', isChosen);
        opt.classList.toggle('bg-success-subtle', isChosen);
        opt.classList.toggle('border-secondary', !isChosen);
    });
}

// ============================================================
// FUZZY: УДАЛЕНИЕ ОДНОЙ ПАРЫ
// ============================================================
async function deleteSimilarPair(key, card) {
    const entry = state.similarPairs.get(key);
    if (!entry) return;

    const { pair, keepId } = entry;

    // Находим, какую книгу удаляем
    const keepBook  = pair.book_a.id === keepId ? pair.book_a : pair.book_b;
    const delBook   = pair.book_a.id === keepId ? pair.book_b : pair.book_a;
    const deleteId  = delBook.id;

    // Простое подтверждение (можно сделать модалку, но для потока — confirm быстрее)
    const ok = confirm(
        `<?php echo __('book_dedup_msg_keep'); ?> "${keepBook.title}" (ID: ${keepId})\n` +
        `<?php echo __('book_dedup_msg_delete'); ?> "${delBook.title}" (ID: ${deleteId})\n\n` +
        `<?php echo __('book_dedup_msg_continue'); ?>`
    );
    if (!ok) return;

    const btn = card.querySelector('.delete-pair-btn');
    btn.disabled = true;
    const orig = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>…';

    try {
        const formData = new URLSearchParams();
        formData.append('action', 'delete_books');
        formData.append('csrf_token', BOOK_DEDUP_CSRF);
        formData.append('keep_id', keepId);
        formData.append('ids[]', deleteId);

        const data = await safeJsonFetch(DEDUP_URL, { method: 'POST', body: formData });
        if (!data.success) throw new Error(data.message || 'Error');

        showNotification(data.message, 'success');

        // Обновляем счётчик
        const el = document.getElementById('deletedCount');
        el.textContent = (parseInt(el.textContent) || 0) + (data.deleted_count || 1);

        // Удаляем карточку
        state.similarPairs.delete(key);
        card.remove();

        const S = state.similar;
        S.totalRendered = state.similarPairs.size;
        document.getElementById('similarBadge').textContent = S.totalRendered;
        document.getElementById('similarLoadedCount').textContent = S.totalRendered;

        if (S.totalRendered === 0) {
            document.getElementById('similarControls').style.display = 'none';
        }
    } catch (err) {
        showNotification('<?php echo __('book_dedup_error'); ?> ' + err.message, 'error');
        btn.disabled = false;
        btn.innerHTML = orig;
    }
}

// ============================================================
// FUZZY: КНОПКА "ПРИМЕНИТЬ РЕКОМЕНДАЦИИ"
// ============================================================
document.getElementById('applyAllSuggestedBtn')?.addEventListener('click', () => {
    for (const [key, entry] of state.similarPairs) {
        if (entry.keepId !== entry.recommendedKeep) {
            updatePairChoice(key, entry.recommendedKeep);
        }
    }
    showNotification('<?php echo __('book_dedup_reset_all_recommended'); ?>', 'info');
});

// ============================================================
// FUZZY: КНОПКА СКАНИРОВАНИЯ
// ============================================================
document.getElementById('scanSimilarBtn')?.addEventListener('click', async function () {
    const btn = this;
    const threshold = parseInt(document.getElementById('thresholdRange').value) / 100;
    state.similar.threshold = threshold;

    btn.disabled = true;
    const orig = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span><?php echo __('book_dedup_scanning'); ?>';

    try {
        await loadSimilarPage(true);
    } catch (err) {
        showNotification('<?php echo __('book_dedup_error'); ?> ' + err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = orig;
    }
});

// ============================================================
// FUZZY: АВТОПОДГРУЗКА
// ============================================================
const similarSentinel = document.getElementById('similarSentinel');
if (similarSentinel) {
    new IntersectionObserver((entries) => {
        if (entries[0].isIntersecting && state.similar.started && state.similar.hasMore) {
            loadSimilarPage(false);
        }
    }, { rootMargin: '600px 0px' }).observe(similarSentinel);
}



// ============================================================
// ПОДТВЕРЖДЕНИЕ УДАЛЕНИЯ
// ============================================================
function openDeleteConfirm(kind, idx) {
    let preview = '';
    let ids = [];
    let keepId = 0;

    const group = state.currentExactGroups[idx];
    if (!group) return;

    keepId = group.suggested_keep;
    ids = group.books.filter(b => b.id != keepId).map(b => b.id);

    const keepBook = group.books.find(b => b.id == keepId);
    preview = `
        <div class="alert alert-info">
            <strong><?php echo __('book_dedup_keep'); ?>:</strong>
            ${escapeHtml(keepBook?.title || '—')}
        </div>
        <p class="mb-1"><strong><?php echo __('book_dedup_will_delete'); ?>:</strong></p>`;
    group.books.filter(b => b.id != keepId).forEach(b => {
        preview += `<div class="small text-muted mb-1">• ${escapeHtml(b.title)} (ID: ${b.id}, ${formatBytes(b.file_size)})</div>`;
    });

    document.getElementById('deletePreview').innerHTML = preview;
    state.pendingDelete = { ids, keepId, kind, idx };
    new bootstrap.Modal(document.getElementById('deleteConfirmModal')).show();
}

document.getElementById('confirmDeleteBtn')?.addEventListener('click', async function () {
    const btn = this;
    const P = state.pendingDelete;
    if (!P || !P.ids || !P.ids.length) return;

    btn.disabled = true;
    const original = btn.innerHTML;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span><?php echo __('book_dedup_deleting'); ?>';

    try {
        const formData = new URLSearchParams();
        formData.append('action', 'delete_books');
        formData.append('csrf_token', BOOK_DEDUP_CSRF);
        formData.append('keep_id', P.keepId);
        P.ids.forEach(id => formData.append('ids[]', id));

        const data = await safeJsonFetch(DEDUP_URL, { method: 'POST', body: formData });
        if (!data.success) throw new Error(data.message || 'Error');

        showNotification(data.message, 'success');

        const el = document.getElementById('deletedCount');
        el.textContent = (parseInt(el.textContent) || 0) + (data.deleted_count || 0);

        // Локальное удаление карточки группы
        state.currentExactGroups.splice(P.idx, 1);
        const card = document.querySelector(`.exact-card[data-group-idx="${P.idx}"]`);
        if (card) card.remove();
        document.getElementById('exactBadge').textContent = state.currentExactGroups.length;
        document.getElementById('exactCount').textContent = state.currentExactGroups.length;

        bootstrap.Modal.getInstance(document.getElementById('deleteConfirmModal')).hide();
        state.pendingDelete = null;
        updateExactSelectionState();
    } catch (err) {
        showNotification('<?php echo __('book_dedup_error'); ?> ' + err.message, 'error');
    } finally {
        btn.disabled = false;
        btn.innerHTML = original;
    }
});

// ============================================================
// СЛАЙДЕР ПОРОГА
// ============================================================
document.getElementById('thresholdRange')?.addEventListener('input', function () {
    document.getElementById('thresholdValue').textContent = this.value + '%';
});

// ============================================================
// ВЫБОР ГРУПП
// ============================================================
function updateExactSelectionState() {
    const container = document.getElementById('exactResults');
    const checked = container.querySelectorAll('.group-checkbox:checked');
    const countEl = document.getElementById('selectedExactCount');
    const btn = document.getElementById('deleteSelectedExactBtn');

    if (countEl) countEl.textContent = checked.length;
    if (btn) btn.disabled = checked.length === 0;

    const all = container.querySelectorAll('.group-checkbox');
    const selectAll = document.getElementById('selectAllExactGroups');
    if (selectAll) {
        selectAll.checked = all.length > 0 && checked.length === all.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < all.length;
    }
}

document.getElementById('selectAllExactGroups')?.addEventListener('change', function () {
    document.querySelectorAll('#exactResults .group-checkbox').forEach(cb => {
        cb.checked = this.checked;
    });
    updateExactSelectionState();
});

// ============================================================
// ПАКЕТНОЕ УДАЛЕНИЕ
// ============================================================
document.getElementById('deleteSelectedExactBtn')?.addEventListener('click', async function () {
    const checked = document.querySelectorAll('#exactResults .group-checkbox:checked');
    if (checked.length === 0) return;
    if (!confirm(`<?php echo __('book_dedup_m_deleted'); ?> ${checked.length} <?php echo __('book_dedup_m_deleted_group'); ?>`)) return;

    const groupsToDelete = [];
    const indicesToRemove = [];

    checked.forEach(cb => {
        const idx = parseInt(cb.dataset.idx);
        const group = state.currentExactGroups[idx];
        if (!group) return;

        const keepId = group.suggested_keep;
        const ids = group.books.filter(b => b.id != keepId).map(b => b.id);
        groupsToDelete.push({ idx, ids, keepId });
        indicesToRemove.push(idx);
    });

    if (groupsToDelete.length === 0) return;

    this.disabled = true;
    const original = this.innerHTML;
    this.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span><?php echo __('book_dedup_m_delete'); ?> (${groupsToDelete.length} <?php echo __('book_dedup_m_delete_group'); ?>)…`;

    try {
        const formData = new URLSearchParams();
        formData.append('action', 'delete_batch');
        formData.append('csrf_token', BOOK_DEDUP_CSRF);
        formData.append('groups', JSON.stringify(groupsToDelete));

        const data = await safeJsonFetch(DEDUP_URL, { method: 'POST', body: formData });
        if (!data.success) throw new Error(data.message || 'Error');

        showNotification(data.message, 'success');

        const el = document.getElementById('deletedCount');
        el.textContent = (parseInt(el.textContent) || 0) + (data.deleted_count || 0);

        // Удаляем DOM-карточки
        indicesToRemove.forEach(idx => {
            const card = document.querySelector(`.exact-card[data-group-idx="${idx}"]`);
            if (card) card.remove();
        });

        // Убираем из массива в обратном порядке
        indicesToRemove.sort((a, b) => b - a).forEach(idx => {
            state.currentExactGroups.splice(idx, 1);
        });

        // Переиндексируем оставшиеся карточки
        document.querySelectorAll('.exact-card').forEach((card, newIdx) => {
            card.dataset.groupIdx = newIdx;
            card.querySelector('.group-checkbox').dataset.idx = newIdx;
            card.querySelector('.delete-group-btn').dataset.idx = newIdx;
        });

        document.getElementById('exactBadge').textContent = state.currentExactGroups.length;
        document.getElementById('exactCount').textContent = state.currentExactGroups.length;
        updateExactSelectionState();
    } catch (err) {
        showNotification('<?php echo __('book_dedup_error'); ?> ' + err.message, 'error');
    } finally {
        this.disabled = false;
        this.innerHTML = original;
    }
});

// ============================================================
// АВТОПОДГРУЗКА
// ============================================================
const sentinel = document.getElementById('exactSentinel');
if (sentinel) {
    new IntersectionObserver((entries) => {
        if (entries[0].isIntersecting && state.exact.started && state.exact.hasMore) {
            loadExactPage(false);
        }
    }, { rootMargin: '600px 0px' }).observe(sentinel);
}
</script>

