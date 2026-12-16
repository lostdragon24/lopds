<?php
// templates/admin/author_deduplicate.php

$stats = $stats ?? [];
$history = $history ?? [];
$csrf_token = $csrf_token ?? '';
$threshold = $threshold ?? 85;
?>

<h1 class="mb-4">
    <i class="fas fa-users me-2 text-primary"></i>
    <?php echo __('author_deduplicate_title'); ?>
</h1>

<!-- Статистика -->
<div class="row mb-4">
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-primary" id="totalAuthors"><?php echo number_format($stats['total'] ?? 0); ?></h2>
                <p class="text-muted mb-0"><?php echo __('author_deduplicate_total_authors'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-warning" id="processedCount">0</h2>
                <p class="text-muted mb-0"><?php echo __('author_deduplicate_processed'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-success" id="mergeCount"><?php echo $mergeCount ?? 0; ?></h2>
                <p class="text-muted mb-0"><?php echo __('author_deduplicate_merged'); ?></p>
            </div>
        </div>
    </div>
</div>

<!-- Настройки -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-light">
        <h6 class="mb-0">
            <i class="fas fa-sliders-h me-2"></i>
            <?php echo __('author_deduplicate_settings'); ?>
        </h6>
    </div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label"><?php echo __('author_deduplicate_threshold'); ?></label>
                <div class="d-flex align-items-center">
                    <input type="range" class="form-range" id="thresholdRange"
                           min="50" max="99" step="1" value="<?php echo $threshold; ?>">
                    <span class="ms-3 fw-bold" id="thresholdValue"><?php echo $threshold; ?>%</span>
                </div>
            </div>
            
            <div class="col-md-3">
                <label class="form-label"><?php echo __('author_deduplicate_batch'); ?></label>
                <select class="form-select" id="batchSize">
                    <option value="20" selected>20</option>
                    <option value="50" >50</option>
                    <option value="100">100</option>
                    <option value="200">200</option>
                    <option value="500">500</option>
                    <option value="1000">1000</option>
                </select>
            </div>
            
            <div class="col-md-3">
                <label class="form-label"><?php echo __('author_deduplicate_search'); ?></label>
                <input type="text" class="form-control" id="searchAuthor" 
                       placeholder="<?php echo __('author_deduplicate_search_placeholder'); ?>">
            </div>
            
            <div class="col-md-3">
                <label class="form-label">&nbsp;</label>
                <button class="btn btn-primary w-100" id="startScanBtn">
                    <i class="fas fa-play me-2"></i>
                    <?php echo __('author_deduplicate_start_scan'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Результаты -->
<div class="card shadow-sm">
    <div class="card-header bg-light d-flex justify-content-between align-items-center">
        <h6 class="mb-0">
            <i class="fas fa-list me-2"></i>
            <?php echo __('author_deduplicate_authors_list'); ?>
            <span class="badge bg-secondary ms-2" id="listCount">0</span>
        </h6>
        <div>
            <span class="badge bg-info" id="progressInfo"><?php echo __('author_deduplicate_ready'); ?></span>
        </div>
    </div>
    <div class="card-body">
        <!-- Прогресс-бар -->
        <div id="progressContainer" style="display: none;">
            <div class="progress mb-3" style="height: 30px;">
                <div class="progress-bar progress-bar-striped progress-bar-animated" 
                     id="progressBar" role="progressbar" 
                     style="width: 0%">0%</div>
            </div>
            <div class="text-center text-muted small" id="progressText">
                <?php echo __('author_deduplicate_processing'); ?>
            </div>
        </div>
        
        <!-- Таблица авторов -->
        <div class="table-responsive" id="authorsTableContainer">
            <table class="table table-hover" id="authorsTable">
<thead>
    <tr>
        <th style="width:40px;"></th>
        <th><?php echo __('author_deduplicate_author'); ?></th>
        <th style="width:80px;"><?php echo __('books'); ?></th>
        <th><?php echo __('author_deduplicate_similar'); ?></th>
        <th style="width:280px;"><?php echo __('actions'); ?></th>
    </tr>
</thead>
                <tbody id="authorsList">
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4">
                            <i class="fas fa-info-circle me-2"></i>
                            <?php echo __('author_deduplicate_start_hint'); ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        
        <!-- Пагинация -->
        <nav id="paginationContainer" style="display: none;">
            <ul class="pagination justify-content-center" id="paginationList">
            </ul>
        </nav>
    </div>
</div>

<!-- История объединений -->
<?php if (!empty($history)) { ?>
    <div class="card shadow-sm mt-4">
        <div class="card-header bg-light">
            <h6 class="mb-0">
                <i class="fas fa-history me-2"></i>
                <?php echo __('author_deduplicate_history'); ?>
            </h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead>
                        <tr>
                            <th><?php echo __('date'); ?></th>
                            <th><?php echo __('author_deduplicate_from'); ?></th>
                            <th><?php echo __('author_deduplicate_to'); ?></th>
                            <th><?php echo __('books'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $entry) { ?>
                            <tr>
                                <td><?php echo $entry['date']; ?></td>
                                <td><code><?php echo htmlspecialchars($entry['from']); ?></code></td>
                                <td><code class="text-success"><?php echo htmlspecialchars($entry['to']); ?></code></td>
                                <td><span class="badge bg-primary"><?php echo $entry['count']; ?></span></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php } ?>

<!-- Модальное окно для подтверждения объединения -->
<div class="modal fade" id="mergeModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-compress me-2 text-warning"></i>
                    <?php echo __('author_deduplicate_merge_confirm_title'); ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p><?php echo __('author_deduplicate_merge_confirm_text'); ?></p>
                <div class="alert alert-info">
                    <strong><?php echo __('author_deduplicate_from'); ?>:</strong>
                    <code id="mergeFrom"></code>
                    <br>
                    <strong><?php echo __('author_deduplicate_to'); ?>:</strong>
                    <code id="mergeTo" class="text-success"></code>
                    <br>
                    <strong><?php echo __('books'); ?>:</strong>
                    <span id="mergeBooks">0</span>
                </div>
                <p class="text-danger small">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    <?php echo __('author_deduplicate_merge_warning'); ?>
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <?php echo __('cancel'); ?>
                </button>
                <button type="button" class="btn btn-danger" id="confirmMergeBtn">
                    <i class="fas fa-compress me-1"></i>
                    <?php echo __('author_deduplicate_merge'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Модальное окно для подтверждения удаления автора -->
<div class="modal fade" id="deleteAuthorModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-trash me-2 text-danger"></i>
                    <?php echo __('author_deduplicate_delete_confirm_title'); ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p><?php echo __('author_deduplicate_delete_confirm_text'); ?></p>
                <div class="alert alert-warning">
                    <strong><?php echo __('author_deduplicate_author'); ?>:</strong>
                    <code id="deleteAuthorName"></code>
                    <br>
                    <strong><?php echo __('books'); ?>:</strong>
                    <span id="deleteAuthorBooks">0</span>
                </div>
                <p class="text-danger small mb-0">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    <?php echo __('author_deduplicate_delete_warning'); ?>
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <?php echo __('cancel'); ?>
                </button>
                <button type="button" class="btn btn-danger" id="confirmDeleteAuthorBtn">
                    <i class="fas fa-trash me-1"></i>
                    <?php echo __('author_deduplicate_delete_author'); ?>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// ============================================
// СОСТОЯНИЕ
// ============================================
let currentPage = 1;
let totalPages = 1;
let totalAuthors = <?php echo $stats['total'] ?? 0; ?>;
let isScanning = false;
let processedCount = 0;
let mergeCount = <?php echo $mergeCount ?? 0; ?>;
let currentThreshold = <?php echo $threshold; ?>;
let currentBatchSize = 500;
let pendingMerges = [];
let searchTimeout = null;
const AUTHOR_DEDUP_CSRF = <?php echo json_encode($csrf_token ?? ''); ?>;

// ============================================
// AJAX ЗАПРОСЫ (без jQuery)
// ============================================
function ajaxRequest(url, method, data, callback, timeout) {
    const xhr = new XMLHttpRequest();
    let finished = false;
    xhr.open(method, url, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.timeout = timeout || 60000;

    if (method === 'POST') {
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    }

    function done(response) {
        if (finished) return;
        finished = true;
        callback(response);
    }

    xhr.onreadystatechange = function() {
        if (xhr.readyState === 4) {
            let response;
            if (xhr.status === 200) {
                try {
                    response = JSON.parse(xhr.responseText);
                } catch (e) {
                    response = { success: false, message: 'Invalid JSON response' };
                }
            } else {
                response = { success: false, message: 'HTTP error: ' + xhr.status };
            }
            done(response);
        }
    };

    xhr.ontimeout = function() {
        done({ success: false, message: 'Request timeout' });
    };

    xhr.onerror = function() {
        done({ success: false, message: 'Network error' });
    };

    if (method === 'POST' && data) {
        xhr.send(new URLSearchParams(data));
    } else if (method === 'GET' && data) {
        xhr.send();
    } else {
        xhr.send();
    }
}

// ============================================
// ЗАГРУЗКА АВТОРОВ
// ============================================
function loadAuthors(page = 1) {
    const search = document.getElementById('searchAuthor').value.trim();
    const perPage = parseInt(document.getElementById('batchSize').value);

    let url = 'ajax/author_search.php?action=get_authors&page=' + page + '&perPage=' + perPage;
    if (search) {
        url += '&search=' + encodeURIComponent(search);
    }

    // Показываем индикатор загрузки
    document.getElementById('authorsList').innerHTML = `
        <tr>
            <td colspan="4" class="text-center py-4">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden"><?php echo __('author_deduplicate_loading'); ?></span>
                </div>
                <p class="mt-2 text-muted"><?php echo __('author_deduplicate_load_auth_list'); ?></p>
            </td>
        </tr>
    `;

    ajaxRequest(url, 'GET', null, function(response) {
        if (response.success) {
            renderAuthors(response.data);
        } else {
            showNotification('<?php echo __('author_deduplicate_error_load_data'); ?> ' + response.message, 'danger');
        }
    });
}

// Новая функция рендеринга с похожими авторами
function renderAuthorsWithSimilar(data) {
    const tbody = document.getElementById('authorsList');
    const countSpan = document.getElementById('listCount');

    currentPage = data.page;
    totalPages = data.totalPages;
    countSpan.textContent = data.total;

    if (data.authors.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    <i class="fas fa-info-circle me-2"></i>
                    ${data.total === 0 ? '<?php echo __('author_deduplicate_author_find'); ?>' : '<?php echo __('author_deduplicate_not_result_find'); ?>'}
                </td>
            </tr>
        `;
        document.getElementById('paginationContainer').style.display = 'none';
        return;
    }

    let html = '';
    data.authors.forEach(function(author, idx) {
        const groupId = 'grp-' + currentPage + '-' + idx;

        let similarHtml = '';
        if (author.similar_authors && author.similar_authors.length > 0) {
            // Собираем всех участников группы: сам автор + похожие
            const allMembers = [
                { name: author.author, books: author.book_count, similarity: 1.0, isMain: true },
                ...author.similar_authors.map(s => ({
                    name: s.name, books: s.books, similarity: s.similarity, isMain: false
                }))
            ];

            // Для каждого участника — строка с radio и checkbox
            let membersHtml = '';
            allMembers.forEach((m, mi) => {
                const radioId = `main-${groupId}-${mi}`;
                const checkId = `chk-${groupId}-${mi}`;
                const isMain = m.isMain;

                membersHtml += `
                    <div class="member-row d-flex align-items-center py-1" data-author="${escapeHtml(m.name)}">
                        <div class="form-check me-2">
                            <input class="form-check-input group-main-radio"
                                   type="radio"
                                   name="main-${groupId}"
                                   id="${radioId}"
                                   value="${escapeHtml(m.name)}"
                                   data-group="${groupId}"
                                   ${isMain ? 'checked' : ''}>
                        </div>
                        <div class="form-check me-2">
                            <input class="form-check-input group-duplicate-checkbox"
                                   type="checkbox"
                                   id="${checkId}"
                                   value="${escapeHtml(m.name)}"
                                   data-group="${groupId}"
                                   data-books="${m.books}"
                                   ${isMain ? 'disabled' : ''}>
                        </div>
                        <label for="${radioId}" class="me-2 mb-0 flex-grow-1" style="cursor:pointer;">
                            <span class="${isMain ? 'text-primary fw-bold' : ''}">${escapeHtml(m.name)}</span>
                            <span class="badge bg-secondary ms-1">${m.books}</span>
                            ${!isMain ? `<span class="badge bg-light text-dark ms-1">${Math.round(m.similarity * 100)}%</span>` : ''}
                            ${isMain ? '<span class="badge bg-primary ms-1"><?php echo __("author_deduplicate_main"); ?></span>' : ''}
                        </label>
                    </div>
                `;
            });

            similarHtml = `
                <div class="similar-group" data-group="${groupId}">
                    <div class="small text-muted mb-1">
                        <i class="fas fa-info-circle me-1"></i>
                        <?php echo __('author_deduplicate_group_hint'); ?>
                    </div>
                    ${membersHtml}
                    <div class="mt-2">
                        <button type="button" class="btn btn-sm btn-success merge-group-btn"
                                data-group="${groupId}">
                            <i class="fas fa-compress me-1"></i>
                            <?php echo __('author_deduplicate_merge_selected'); ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary select-all-group-btn ms-1"
                                data-group="${groupId}">
                            <?php echo __('select_all'); ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary deselect-all-group-btn ms-1"
                                data-group="${groupId}">
                            <?php echo __('deselect_all'); ?>
                        </button>
                    </div>
                </div>
            `;
        } else {
            similarHtml = '<span class="text-muted"><?php echo __('author_deduplicate_no_matches_found'); ?></span>';
        }

        html += `
            <tr data-author="${escapeHtml(author.author)}" data-books="${author.book_count}">
                <td></td>
                <td><strong>${escapeHtml(author.author)}</strong></td>
                <td><span class="badge bg-primary">${author.book_count}</span></td>
                <td class="similar-results">${similarHtml}</td>
                <td>
                    <button class="btn btn-sm btn-outline-info find-similar-btn"
                            data-author="${escapeHtml(author.author)}">
                        <i class="fas fa-search me-1"></i>
                        <?php echo __('author_deduplicate_find'); ?>
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;

    if (totalPages > 1) {
        document.getElementById('paginationContainer').style.display = 'block';
        renderPagination();
    } else {
        document.getElementById('paginationContainer').style.display = 'none';
    }

    attachSimilarHandlers();  // обработчики кнопок внутри групп
    attachEventHandlers();    // стандартные обработчики find-similar
}

// Обработчики для похожих авторов
function attachSimilarHandlers() {
    // --- Объединить выбранных в группе ---
    document.querySelectorAll('.merge-group-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const groupId = this.dataset.group;
            const groupEl = document.querySelector(`.similar-group[data-group="${groupId}"]`);
            if (!groupEl) return;

            const mainRadio = groupEl.querySelector(`input[name="main-${groupId}"]:checked`);
            if (!mainRadio) {
                showNotification('<?php echo __('author_deduplicate_choose_main'); ?>', 'warning');
                return;
            }
            const mainAuthor = mainRadio.value;

            const checked = groupEl.querySelectorAll('.group-duplicate-checkbox:checked');
            const duplicates = [];
            checked.forEach(function (cb) { duplicates.push(cb.value); });

            if (duplicates.length === 0) {
                showNotification('<?php echo __('author_deduplicate_choose_at_least_one'); ?>', 'warning');
                return;
            }

            const ok = confirm(
                '<?php echo __('author_deduplicate_confirm_merge_main'); ?> "' + mainAuthor + '"\n' +
                '<?php echo __('author_deduplicate_confirm_merge_dupes'); ?>\n' +
                duplicates.map(function (d) { return '  • ' + d; }).join('\n') + '\n\n' +
                '<?php echo __('author_deduplicate_msg_continue'); ?>'
            );
            if (!ok) return;

            mergeAuthorsBatch(mainAuthor, duplicates, this);
        });
    });

    // --- Выбрать всех в группе ---
    document.querySelectorAll('.select-all-group-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const groupId = this.dataset.group;
            const groupEl = document.querySelector(`.similar-group[data-group="${groupId}"]`);
            if (!groupEl) return;
            const mainRadio = groupEl.querySelector(`input[name="main-${groupId}"]:checked`);
            const mainName = mainRadio ? mainRadio.value : null;
            groupEl.querySelectorAll('.group-duplicate-checkbox').forEach(function (cb) {
                if (cb.value !== mainName) cb.checked = true;
            });
        });
    });

    // --- Снять всех в группе ---
    document.querySelectorAll('.deselect-all-group-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const groupId = this.dataset.group;
            const groupEl = document.querySelector(`.similar-group[data-group="${groupId}"]`);
            if (!groupEl) return;
            groupEl.querySelectorAll('.group-duplicate-checkbox').forEach(function (cb) {
                cb.checked = false;
            });
        });
    });

    // --- Переключение главного автора (radio) ---
    document.querySelectorAll('.group-main-radio').forEach(function (radio) {
        radio.addEventListener('change', function () {
            const groupId = this.dataset.group;
            const groupEl = document.querySelector(`.similar-group[data-group="${groupId}"]`);
            if (!groupEl) return;

            groupEl.querySelectorAll('.group-duplicate-checkbox').forEach(function (cb) {
                const isMain = (cb.value === this.value);
                cb.disabled = isMain;
                if (isMain) cb.checked = false;
            }, this);

            groupEl.querySelectorAll('.member-row').forEach(function (row) {
                row.classList.toggle('bg-light', row.dataset.author === this.value);
            }, this);
        });
    });
}


function mergeAuthorsBatch(mainAuthor, duplicates, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Объединение...';

    const data = {
        action: 'merge_batch',
        csrf_token: AUTHOR_DEDUP_CSRF,
        main: mainAuthor,
        duplicates: JSON.stringify(duplicates),
    };

    ajaxRequest('ajax/author_search.php', 'POST', data, function (response) {
        btn.disabled = false;
        btn.innerHTML = orig;

        if (!response.success) {
            showNotification('❌ ' + response.message, 'danger');
            return;
        }

        mergeCount += response.updated || 0;
        document.getElementById('mergeCount').textContent = mergeCount;
        showNotification('✅ ' + response.message, 'success');

        const groupEl = document.querySelector(`.similar-group[data-group="${btn.dataset.group}"]`);
        if (groupEl) {
            groupEl.innerHTML = '<span class="text-success small">✓ ' + response.message + '</span>';
        }
    });
}


// ============================================
// ОТРИСОВКА АВТОРОВ
// ============================================
function renderAuthors(data) {
    const tbody = document.getElementById('authorsList');
    const countSpan = document.getElementById('listCount');

    currentPage = data.page;
    totalPages = data.totalPages;
    countSpan.textContent = data.total;

    if (!data.authors || data.authors.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="5" class="text-center text-muted py-4">
                    <i class="fas fa-info-circle me-2"></i>
                    ${data.total === 0 ? '<?php echo __('author_deduplicate_author_find'); ?>' : '<?php echo __('author_deduplicate_nothing_find'); ?>'}
                </td>
            </tr>
        `;
        document.getElementById('paginationContainer').style.display = 'none';
        return;
    }

    let html = '';

    data.authors.forEach(function (author, idx) {
        const groupId = 'grp-' + currentPage + '-' + idx;

        // ---------- Формируем блок похожих ----------
        let similarHtml = '';

        if (author.similar_authors && author.similar_authors.length > 0) {
            // Все участники группы: сам автор (главный по умолчанию) + похожие
            const members = [
                {
                    name: author.author,
                    books: author.book_count,
                    similarity: 1.0,
                    isMain: true,
                },
                ...author.similar_authors.map(function (s) {
                    return {
                        name: s.name,
                        books: s.books,
                        similarity: s.similarity,
                        isMain: false,
                    };
                }),
            ];

            let membersHtml = '';
            members.forEach(function (m, mi) {
                const radioId = 'main-' + groupId + '-' + mi;
                const checkId = 'chk-' + groupId + '-' + mi;
                const isMain = m.isMain;

                membersHtml += `
                    <div class="member-row d-flex align-items-center py-1 ${isMain ? 'bg-light' : ''}"
                         data-author="${escapeHtml(m.name)}">
                        <div class="form-check me-2" title="<?php echo __('author_deduplicate_main'); ?>">
                            <input class="form-check-input group-main-radio"
                                   type="radio"
                                   name="main-${groupId}"
                                   id="${radioId}"
                                   value="${escapeHtml(m.name)}"
                                   data-group="${groupId}"
                                   ${isMain ? 'checked' : ''}>
                        </div>
                        <div class="form-check me-2" title="<?php echo __('author_deduplicate_merge_selected'); ?>">
                            <input class="form-check-input group-duplicate-checkbox"
                                   type="checkbox"
                                   id="${checkId}"
                                   value="${escapeHtml(m.name)}"
                                   data-group="${groupId}"
                                   data-books="${m.books}"
                                   ${isMain ? 'disabled' : ''}>
                        </div>
                        <label for="${radioId}" class="mb-0 flex-grow-1" style="cursor:pointer;">
                            <span class="${isMain ? 'text-primary fw-bold' : ''}">
                                ${escapeHtml(m.name)}
                            </span>
                            <span class="badge bg-secondary ms-1">${m.books}</span>
                            ${!isMain ? `<span class="badge bg-light text-dark ms-1">${Math.round(m.similarity * 100)}%</span>` : ''}
                            ${isMain ? '<span class="badge bg-primary ms-1"><?php echo __('author_deduplicate_main'); ?></span>' : ''}
                        </label>
                    </div>
                `;
            });

            similarHtml = `
                <div class="similar-group" data-group="${groupId}">
                    <div class="small text-muted mb-1">
                        <i class="fas fa-info-circle me-1"></i>
                        <?php echo __('author_deduplicate_group_hint'); ?>
                    </div>
                    ${membersHtml}
                    <div class="mt-2">
                        <button type="button" class="btn btn-sm btn-success merge-group-btn"
                                data-group="${groupId}">
                            <i class="fas fa-compress me-1"></i>
                            <?php echo __('author_deduplicate_merge_selected'); ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary select-all-group-btn ms-1"
                                data-group="${groupId}">
                            <?php echo __('select_all'); ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary deselect-all-group-btn ms-1"
                                data-group="${groupId}">
                            <?php echo __('deselect_all'); ?>
                        </button>
                    </div>
                </div>
            `;
        } else {
            similarHtml = '<span class="text-muted"><?php echo __('author_deduplicate_no_matches_found'); ?></span>';
        }

        // ---------- Строка таблицы ----------
        html += `
            <tr data-author="${escapeHtml(author.author)}" data-books="${author.book_count}">
                <td></td>
                <td><strong>${escapeHtml(author.author)}</strong></td>
                <td><span class="badge bg-primary">${author.book_count}</span></td>
                <td class="similar-results">${similarHtml}</td>
                <td>
                    <button class="btn btn-sm btn-outline-info find-similar-btn"
                            data-author="${escapeHtml(author.author)}">
                        <i class="fas fa-search me-1"></i>
                        <?php echo __('author_deduplicate_find'); ?>
                    </button>
                    <button class="btn btn-sm btn-success merge-selected-btn"
                            data-author="${escapeHtml(author.author)}"
                            style="display:none;">
                        <i class="fas fa-compress me-1"></i>
                        <?php echo __('author_deduplicate_merge'); ?>
                    </button>
                    <a class="btn btn-sm btn-outline-secondary"
                       href="../index.php?author=${encodeURIComponent(author.author)}"
                       target="_blank" rel="noopener"
                       title="<?php echo __('author_deduplicate_view_books'); ?>">
                        <i class="fas fa-book-open me-1"></i>
                        <?php echo __('author_deduplicate_view_books'); ?>
                    </a>
                    <button class="btn btn-sm btn-outline-danger delete-author-btn"
                            data-author="${escapeHtml(author.author)}"
                            data-books="${author.book_count}"
                            title="<?php echo __('author_deduplicate_delete_author'); ?>">
                        <i class="fas fa-trash me-1"></i>
                        <?php echo __('author_deduplicate_delete_author'); ?>
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;

    // ---------- Пагинация ----------
    if (totalPages > 1) {
        document.getElementById('paginationContainer').style.display = 'block';
        renderPagination();
    } else {
        document.getElementById('paginationContainer').style.display = 'none';
    }

    // ---------- Обработчики ----------
    attachSimilarHandlers();   // группы (radio, checkbox, кнопки групп)
    attachEventHandlers();     // find-similar, merge-selected, поиск

    // Подсветка главного автора при инициализации
    document.querySelectorAll('.similar-group').forEach(function (groupEl) {
        const checked = groupEl.querySelector('input[type="radio"]:checked');
        if (!checked) return;
        groupEl.querySelectorAll('.member-row').forEach(function (row) {
            row.classList.toggle('bg-light', row.dataset.author === checked.value);
        });
    });
}

// НОВАЯ ФУНКЦИЯ: Автоматический поиск похожих для всех авторов на странице
function autoFindSimilarForAll() {
    const buttons = document.querySelectorAll('.find-similar-btn');
    let index = 0;

    function processNext() {
        if (index >= buttons.length) {
            return; // Все обработаны
        }

        const button = buttons[index];
        const author = button.dataset.author;

        // Запускаем поиск
        findSimilar(author, button);

        index++;

        // Небольшая задержка между запросами, чтобы не перегружать сервер
        setTimeout(processNext, 200);
    }

    processNext();
}

// ============================================
// ПАГИНАЦИЯ
// ============================================
function renderPagination() {
    const pagination = document.getElementById('paginationList');
    let html = '';
    
    if (currentPage > 1) {
        html += `<li class="page-item"><a class="page-link" href="#" data-page="${currentPage - 1}">&laquo;</a></li>`;
    }
    
    let start = Math.max(1, currentPage - 3);
    let end = Math.min(totalPages, currentPage + 3);
    
    if (start > 1) {
        html += `<li class="page-item"><a class="page-link" href="#" data-page="1">1</a></li>`;
        if (start > 2) html += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
    }
    
    for (let i = start; i <= end; i++) {
        html += `<li class="page-item ${i === currentPage ? 'active' : ''}">
                    <a class="page-link" href="#" data-page="${i}">${i}</a>
                </li>`;
    }
    
    if (end < totalPages) {
        if (end < totalPages - 1) html += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
        html += `<li class="page-item"><a class="page-link" href="#" data-page="${totalPages}">${totalPages}</a></li>`;
    }
    
    if (currentPage < totalPages) {
        html += `<li class="page-item"><a class="page-link" href="#" data-page="${currentPage + 1}">&raquo;</a></li>`;
    }
    
    pagination.innerHTML = html;
    
    // Обработчики для пагинации
    pagination.querySelectorAll('a.page-link').forEach(function(link) {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            const page = parseInt(this.dataset.page);
            if (!isNaN(page)) {
                loadAuthors(page);
            }
        });
    });
}

// ============================================
// ПОИСК ПОХОЖИХ АВТОРОВ
// ============================================
function findSimilar(author, button) {
    const row = button.closest('tr');
    const resultsSpan = row.querySelector('.similar-results');
    const mergeBtn = row.querySelector('.merge-selected-btn');

    button.disabled = true;
    button.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Поиск...';

    const url = 'ajax/author_search.php?action=find_similar&author=' + encodeURIComponent(author) +
                '&threshold=' + (currentThreshold / 100) + '&limit=5';

    ajaxRequest(url, 'GET', null, function(response) {
        button.disabled = false;
        button.innerHTML = '<i class="fas fa-search me-1"></i> <?php echo __('author_deduplicate_find'); ?>';
        button.dataset.loaded = 'true';

        if (!response.success || !response.similar || response.similar.length === 0) {
            resultsSpan.innerHTML = '<span class="text-muted small"><?php echo __('author_deduplicate_no_matches_found'); ?></span>';
            mergeBtn.style.display = 'none';
            return;
        }

        // Строим группу: главный (сам автор, radio selected) + похожие (checkbox)
        const groupId = 'grp-' + currentPage + '-' + Math.random().toString(36).slice(2, 8);

        const members = [
            { name: author, books: parseInt(row.dataset.books, 10) || 0, similarity: 1.0, isMain: true },
            ...response.similar.map(s => ({ name: s.name, books: s.books, similarity: s.similarity, isMain: false })),
        ];

        let membersHtml = '';
        members.forEach((m, mi) => {
            const radioId = 'main-' + groupId + '-' + mi;
            const checkId = 'chk-' + groupId + '-' + mi;
            const isMain = m.isMain;

            membersHtml += `
                <div class="member-row d-flex align-items-center py-1 ${isMain ? 'bg-light' : ''}"
                     data-author="${escapeHtml(m.name)}">
                    <div class="form-check me-2" title="<?php echo __('author_deduplicate_main'); ?>">
                        <input class="form-check-input group-main-radio" type="radio"
                               name="main-${groupId}" id="${radioId}"
                               value="${escapeHtml(m.name)}"
                               data-group="${groupId}"
                               ${isMain ? 'checked' : ''}>
                    </div>
                    <div class="form-check me-2" title="<?php echo __('author_deduplicate_merge_selected'); ?>">
                        <input class="form-check-input group-duplicate-checkbox" type="checkbox"
                               id="${checkId}"
                               value="${escapeHtml(m.name)}"
                               data-group="${groupId}"
                               data-books="${m.books}"
                               ${isMain ? 'disabled' : ''}>
                    </div>
                    <label for="${radioId}" class="mb-0 flex-grow-1" style="cursor:pointer;">
                        <span class="${isMain ? 'text-primary fw-bold' : ''}">${escapeHtml(m.name)}</span>
                        <span class="badge bg-secondary ms-1">${m.books}</span>
                        ${!isMain ? `<span class="badge bg-light text-dark ms-1">${Math.round(m.similarity * 100)}%</span>` : ''}
                        ${isMain ? '<span class="badge bg-primary ms-1"><?php echo __('author_deduplicate_main'); ?></span>' : ''}
                    </label>
                </div>
            `;
        });

        resultsSpan.innerHTML = `
            <div class="similar-group" data-group="${groupId}">
                <div class="small text-muted mb-1">
                    <i class="fas fa-info-circle me-1"></i>
                    <?php echo __('author_deduplicate_group_hint'); ?>
                </div>
                ${membersHtml}
                <div class="mt-2">
                    <button type="button" class="btn btn-sm btn-success merge-group-btn" data-group="${groupId}">
                        <i class="fas fa-compress me-1"></i>
                        <?php echo __('author_deduplicate_merge_selected'); ?>
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary select-all-group-btn ms-1" data-group="${groupId}">
                        <?php echo __('select_all'); ?>
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary deselect-all-group-btn ms-1" data-group="${groupId}">
                        <?php echo __('deselect_all'); ?>
                    </button>
                </div>
            </div>
        `;

        mergeBtn.style.display = 'none'; // старую кнопку больше не используем
        attachSimilarHandlers();         // вешаем обработчики на новую группу
    });
}

// ============================================
// ОБЪЕДИНЕНИЕ АВТОРОВ
// ============================================
function showMergeModal(main, duplicate, books) {
    document.getElementById('mergeFrom').textContent = duplicate;
    document.getElementById('mergeTo').textContent = main;
    document.getElementById('mergeBooks').textContent = books || '?';
    
    document.getElementById('confirmMergeBtn').dataset.main = main;
    document.getElementById('confirmMergeBtn').dataset.duplicate = duplicate;
    
    const modal = new bootstrap.Modal(document.getElementById('mergeModal'));
    modal.show();
}

document.getElementById('confirmMergeBtn').addEventListener('click', function() {
    const main = this.dataset.main;
    const duplicate = this.dataset.duplicate;
    const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';

    this.disabled = true;
    this.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> <?php echo __('author_deduplicate_merge3'); ?>...';

    const data = {
        action: 'merge',
        main: main,
        duplicate: duplicate,
        csrf_token: csrfToken
    };

    ajaxRequest('ajax/author_search.php', 'POST', data, function(response) {
        const modal = bootstrap.Modal.getInstance(document.getElementById('mergeModal'));
        modal.hide();

        if (response.success) {
            mergeCount += response.updated || 0;
            document.getElementById('mergeCount').textContent = mergeCount;
            showNotification('✅ ' + response.message, 'success');

            // Обновляем только текущую строку вместо всей страницы
            let row = null;
            document.querySelectorAll('#authorsList tr[data-author]').forEach(function (r) {
                if (r.dataset.author === main) row = r;
            });
            if (row) {
                const similarSpan = row.querySelector('.similar-results');
                const mergeBtn = row.querySelector('.merge-selected-btn');
                const findBtn = row.querySelector('.find-similar-btn');

                similarSpan.innerHTML = '<span class="text-success small">✓ <?php echo __('author_deduplicate_merged'); ?></span>';
                mergeBtn.style.display = 'none';
                findBtn.dataset.loaded = 'false';
            }
        } else {
            showNotification('❌ ' + response.message, 'danger');
        }

        document.getElementById('confirmMergeBtn').disabled = false;
        document.getElementById('confirmMergeBtn').innerHTML = '<i class="fas fa-compress me-1"></i> <?php echo __('author_deduplicate_merge'); ?>';
    });
});


// ============================================
// УДАЛЕНИЕ АВТОРА (ВСЕХ ЕГО КНИГ)
// ============================================
let deleteAuthorName = '';

function showDeleteAuthorModal(author, books) {
    deleteAuthorName = author;
    document.getElementById('deleteAuthorName').textContent = author;
    document.getElementById('deleteAuthorBooks').textContent = books || '?';

    const modal = new bootstrap.Modal(document.getElementById('deleteAuthorModal'));
    modal.show();
}

document.getElementById('confirmDeleteAuthorBtn').addEventListener('click', function() {
    const author = deleteAuthorName;
    if (!author) return;

    this.disabled = true;
    this.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> <?php echo __('author_deduplicate_delete_author'); ?>...';

    const data = {
        action: 'delete_author',
        author: author,
        csrf_token: AUTHOR_DEDUP_CSRF
    };

    ajaxRequest('ajax/author_search.php', 'POST', data, function(response) {
        const modal = bootstrap.Modal.getInstance(document.getElementById('deleteAuthorModal'));
        if (modal) modal.hide();

        const btn = document.getElementById('confirmDeleteAuthorBtn');
        btn.disabled = false;
        btn.innerHTML = '<i class="fas fa-trash me-1"></i> <?php echo __('author_deduplicate_delete_author'); ?>';

        if (response.success) {
            showNotification('✅ ' + response.message, 'success');

            // Убираем строку автора из таблицы
            const rows = document.querySelectorAll('#authorsList tr[data-author]');
            rows.forEach(function(row) {
                if (row.dataset.author === author) {
                    row.remove();
                }
            });

            // Перезагружаем список, чтобы подтянуть актуальные данные
            loadAuthors(currentPage);
        } else {
            showNotification('❌ ' + response.message, 'danger');
        }
    }, 300000);
});


// ============================================
// ОБЪЕДИНЕНИЕ ВЫБРАННОГО АВТОРА
// ============================================
function mergeSelectedAuthor(author, button) {
    const row = button.closest('tr');
    const selectedRadio = row.querySelector('input[type="radio"]:checked');

    if (!selectedRadio) {
        showNotification('<?php echo __('author_deduplicate_merge_bath'); ?> ', 'warning');
        return;
    }

    const duplicate = selectedRadio.dataset.duplicate;
    const books = selectedRadio.dataset.books;
    showMergeModal(author, duplicate, books);
}


// ============================================
// СКАНИРОВАНИЕ ВСЕХ АВТОРОВ (ПОШАГОВОЕ)
// ============================================
function startScan() {
    if (isScanning) return;
    isScanning = true;
    
    document.getElementById('startScanBtn').disabled = true;
    document.getElementById('startScanBtn').innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i> <?php echo __('author_deduplicate_scan'); ?>...';
    document.getElementById('progressContainer').style.display = 'block';
    document.getElementById('progressInfo').textContent = '<?php echo __('author_deduplicate_scan'); ?>...';
    document.getElementById('progressInfo').className = 'badge bg-warning';
    
    processedCount = 0;
    let page = 1;
    const perPage = parseInt(document.getElementById('batchSize').value);
    const total = <?php echo $stats['total'] ?? 0; ?>;
    pendingMerges = [];
    
    function processNextPage() {
        const url = 'ajax/author_search.php?action=get_authors&page=' + page + '&perPage=' + perPage;
        
        ajaxRequest(url, 'GET', null, function(response) {
            if (!response.success || !response.data.authors || response.data.authors.length === 0) {
                finishScan();
                return;
            }
            
            // Обрабатываем каждого автора последовательно
            let index = 0;
            
            function processNextAuthor() {
                if (index >= response.data.authors.length) {
                    page++;
                    if (page <= response.data.totalPages) {
                        setTimeout(processNextPage, 100);
                    } else {
                        finishScan();
                    }
                    return;
                }
                
                const author = response.data.authors[index];
                const simUrl = 'ajax/author_search.php?action=find_similar&author=' + encodeURIComponent(author.author) + 
                              '&threshold=' + (currentThreshold / 100) + '&limit=5';
                
                ajaxRequest(simUrl, 'GET', null, function(simResponse) {
                    if (simResponse.success && simResponse.similar && simResponse.similar.length > 0) {
                        const bestMatch = simResponse.similar[0];
                        if (bestMatch.similarity >= currentThreshold / 100) {
                            pendingMerges.push({
                                main: bestMatch.name,
                                duplicate: author.author,
                                books: author.book_count
                            });
                        }
                    }
                    
                    processedCount++;
                    const progress = Math.min(100, (processedCount / total) * 100);
                    document.getElementById('progressBar').style.width = progress + '%';
                    document.getElementById('progressBar').textContent = Math.round(progress) + '%';
                    document.getElementById('progressText').textContent = 
                        '<?php echo __('author_deduplicate_msg_proc_auth'); ?>' + processedCount + '<?php echo __('author_deduplicate_msg_proc_auth_from'); ?>' + total + '<?php echo __('author_deduplicate_msg_proc_auth_a'); ?>';
                    
                    index++;
                    setTimeout(processNextAuthor, 50);
                });
            }
            
            processNextAuthor();
        });
    }
    
    function finishScan() {
        isScanning = false;
        document.getElementById('startScanBtn').disabled = false;
        document.getElementById('startScanBtn').innerHTML = '<i class="fas fa-play me-2"></i><?php echo __('author_deduplicate_start_scan'); ?> ';
        
        document.getElementById('progressInfo').textContent = '<?php echo __('author_deduplicate_scan_Done'); ?> ';
        document.getElementById('progressInfo').className = 'badge bg-success';
        
        // Показываем найденные дубликаты
        if (pendingMerges.length > 0) {
            showNotification('<?php echo __('author_deduplicate_found'); ?> ' + pendingMerges.length + ' <?php echo __('author_deduplicate_merge2'); ?>', 'info');
            loadAuthors(1);
        } else {
            showNotification('<?php echo __('author_deduplicate_not_found'); ?>', 'success');
        }
        
        document.getElementById('processedCount').textContent = processedCount;
    }
    
    processNextPage();
}

// ============================================
// ОБРАБОТЧИКИ СОБЫТИЙ
// ============================================
function attachEventHandlers() {
    // Кнопки "Найти похожих"
    document.querySelectorAll('.find-similar-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const author = this.dataset.author;
            findSimilar(author, this);
        });
    });

    // Кнопки "Объединить выбранное"
    document.querySelectorAll('.merge-selected-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const author = this.dataset.author;
            mergeSelectedAuthor(author, this);
        });
    });

    // Кнопки "Удалить автора"
    document.querySelectorAll('.delete-author-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            showDeleteAuthorModal(this.dataset.author, parseInt(this.dataset.books, 10) || 0);
        });
    });

    // ПОИСК с debounce
    const searchInput = document.getElementById('searchAuthor');
    searchInput.addEventListener('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(function() {
            loadAuthors(1);
        }, 500); // Увеличили задержку до 500мс
    });

    // Enter в поле поиска
    searchInput.addEventListener('keyup', function(e) {
        if (e.key === 'Enter') {
            clearTimeout(searchTimeout);
            loadAuthors(1);
        }
    });
}


// ============================================
// ИНИЦИАЛИЗАЦИЯ
// ============================================
document.addEventListener('DOMContentLoaded', function() {
    // Загружаем первую страницу
    loadAuthors(1);

    // Кнопка сканирования
    document.getElementById('startScanBtn').addEventListener('click', startScan);

    // Порог
    document.getElementById('thresholdRange').addEventListener('input', function() {
        currentThreshold = parseInt(this.value);
        document.getElementById('thresholdValue').textContent = currentThreshold + '%';
    });
});

</script>

