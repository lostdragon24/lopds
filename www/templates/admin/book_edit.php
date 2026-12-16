<!-- templates/admin/book_edit.php -->
<?php
$action = $action ?? 'edit';
$book = $book ?? null;
$genres = $genres ?? [];
$csrf_token = $csrf_token ?? '';
$error = $_SESSION['upload_error'] ?? '';
unset($_SESSION['upload_error']);

$pageTitle = 'edit' === $action ? __('admin_book_edit_title') : __('admin_book_add_title');
?>

<h1 class="mb-4">
    <i class="fas fa-<?php echo 'edit' === $action ? 'edit' : 'plus'; ?> me-2"></i>
    <?php echo $pageTitle; ?>
</h1>

<?php if ($error) { ?>
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="fas fa-exclamation-circle me-2"></i>
        <?php echo htmlspecialchars($error); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php } ?>

<div class="card">
    <div class="card-body">
        <form method="post" action="index.php" id="bookForm" enctype="multipart/form-data">
            <input type="hidden" name="action" value="book_save">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <?php if ($book && isset($book['id'])) { ?>
                <input type="hidden" name="id" value="<?php echo $book['id']; ?>">
            <?php } ?>
            

 <!-- Поле для загрузки файла (только для новых книг) -->
<?php if ('add' === $action) { ?>
<div class="mb-3">
    <label class="form-label required">
        <?php echo __('admin_book_field_file'); ?>
        <span class="text-danger">*</span>
    </label>
    <input type="file" class="form-control" name="book_file" id="bookFile"
           accept=".fb2,.epub,.pdf,.txt,.zip"
           required
           onchange="checkFileType(this)">
    <div class="form-text">
        <i class="fas fa-info-circle me-1"></i>
        <?php echo __('admin_book_file_hint'); ?>
    </div>
    <div id="fileTypeError" class="text-danger mt-1" style="display: none;"></div>

    <!-- Индикатор загрузки метаданных -->
    <div id="metadataLoading" class="alert alert-info mt-2" style="display: none;">
        <i class="fas fa-spinner fa-spin me-2"></i>
        <?php echo __('reading_metadata'); ?>
    </div>

    <!-- Сообщение об успехе -->
    <div id="metadataSuccess" class="alert alert-success mt-2" style="display: none;">
        <i class="fas fa-magic me-2"></i>
        <span id="metadataSuccessText"><?php echo __('metadata_populated'); ?></span>
    </div>

    <!-- Сообщение об ошибке -->
    <div id="metadataError" class="alert alert-warning mt-2" style="display: none;">
        <i class="fas fa-exclamation-triangle me-2"></i>
        <span id="metadataErrorText"></span>
    </div>

    <div id="duplicateWarning" class="alert alert-warning mt-2" style="display: none;">
    <div class="d-flex">
        <div class="me-3">
            <i class="fas fa-copy fa-2x"></i>
        </div>
        <div id="duplicateWarningContent" class="flex-grow-1"></div>
    </div>
</div>



</div>
<?php } ?>



            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label required">
                        <?php echo __('admin_book_field_title'); ?>
                        <span class="text-danger">*</span>
                    </label>
                    <input type="text" class="form-control" name="title" 
                           value="<?php echo htmlspecialchars($book['title'] ?? ''); ?>" 
                           required
                           placeholder="<?php echo __('book_untitled'); ?>">
                </div>
                
                <div class="col-md-6 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_author'); ?>
                    </label>
                    <input type="text" class="form-control" name="author" 
                           value="<?php echo htmlspecialchars($book['author'] ?? ''); ?>"
                           placeholder="<?php echo __('book_unknown_author'); ?>">
                </div>
            </div>
            
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_series'); ?>
                    </label>
                    <input type="text" class="form-control" name="series" 
                           value="<?php echo htmlspecialchars($book['series'] ?? ''); ?>"
                           placeholder="<?php echo __('admin_book_series_placeholder'); ?>">
                </div>
                
                <div class="col-md-6 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_series_num'); ?>
                    </label>
                    <input type="number" class="form-control" name="series_number" 
                           value="<?php echo htmlspecialchars($book['series_number'] ?? ''); ?>"
                           min="1"
                           step="1"
                           placeholder="<?php echo __('admin_book_series_num_placeholder'); ?>">
                </div>
            </div>
            
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_genre'); ?>
                    </label>
                    <select class="form-select" name="genre" id="genreSelect">
                        <option value=""><?php echo __('admin_book_field_genre_select'); ?></option>
                        <?php foreach ($genres as $code => $name) { ?>
                            <option value="<?php echo htmlspecialchars($code); ?>"
                                <?php echo ($book['genre'] ?? '') === $code ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($name); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>
                
    <div class="row">
    <div class="col-md-6 mb-3">
        <label class="form-label">
            <?php echo __('admin_book_field_format'); ?>
        </label>
        <select class="form-select" name="file_type" id="file_type">
            <option value=""><?php echo __('admin_book_format_select'); ?></option>
            <option value="fb2" <?php echo (($book['file_type'] ?? '') === 'fb2') ? 'selected' : ''; ?>>FB2</option>
            <option value="epub" <?php echo (($book['file_type'] ?? '') === 'epub') ? 'selected' : ''; ?>>EPUB</option>
            <option value="pdf" <?php echo (($book['file_type'] ?? '') === 'pdf') ? 'selected' : ''; ?>>PDF</option>
            <option value="txt" <?php echo (($book['file_type'] ?? '') === 'txt') ? 'selected' : ''; ?>>TXT</option>
            <option value="mobi" <?php echo (($book['file_type'] ?? '') === 'mobi') ? 'selected' : ''; ?>>MOBI</option>
            <option value="zip" <?php echo (($book['file_type'] ?? '') === 'zip') ? 'selected' : ''; ?>>ZIP</option>
            <option value="rar" <?php echo (($book['file_type'] ?? '') === 'rar') ? 'selected' : ''; ?>>RAR</option>
        </select>
        <div class="form-text">
            <i class="fas fa-info-circle me-1"></i>
            <?php echo __('book_format'); ?>
        </div>
    </div>
    
            <div class="col-md-6 mb-3">
                <label class="form-label">
                    <?php echo __('book_added'); ?>
                </label>
                <input type="text" class="form-control bg-light"
               value="<?php echo htmlspecialchars($book['added_date'] ?? date('Y-m-d H:i:s')); ?>" 
               readonly disabled>
            </div>
        </div>

                <div class="col-md-4 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_year'); ?>
                    </label>
                    <input type="number" class="form-control" name="year" 
                           value="<?php echo htmlspecialchars($book['year'] ?? ''); ?>"
                           min="0"
                           max="<?php echo date('Y'); ?>"
                           placeholder="<?php echo __('admin_book_year_placeholder'); ?>">
                </div>
                
                <div class="col-md-4 mb-3">
                    <label class="form-label">
                        <?php echo __('admin_book_field_lang'); ?>
                    </label>
                    <input type="text" class="form-control" name="language" 
                           value="<?php echo htmlspecialchars($book['language'] ?? ''); ?>"
                           placeholder="<?php echo __('admin_book_lang_placeholder'); ?>">
                </div>
            </div>
            
            <div class="mb-3">
                <label class="form-label">
                    <?php echo __('admin_book_field_publisher'); ?>
                </label>
                <input type="text" class="form-control" name="publisher" 
                       value="<?php echo htmlspecialchars($book['publisher'] ?? ''); ?>"
                       placeholder="<?php echo __('admin_book_publisher_placeholder'); ?>">
            </div>


            <div class="mb-3">
                <label class="form-label">
                    <?php echo __('admin_book_field_description'); ?>
                </label>
                <textarea class="form-control" name="description" rows="6" 
                          placeholder="<?php echo __('admin_book_description_placeholder'); ?>"><?php echo htmlspecialchars($book['description'] ?? ''); ?></textarea>
            </div>
            
            <?php if ($book && isset($book['file_path']) && $book['file_path']) { ?>
            <div class="mb-3">
                <label class="form-label">
                    <?php echo __('book_path'); ?>
                </label>
                <div class="input-group">
                    <input type="text" class="form-control bg-light" 
                           value="<?php echo htmlspecialchars($book['file_path']); ?>" 
                           readonly>
                    <?php if (file_exists($book['file_path'])) { ?>
                        <span class="input-group-text text-success">
                            <i class="fas fa-check-circle"></i>
                        </span>
                    <?php } else { ?>
                        <span class="input-group-text text-danger">
                            <i class="fas fa-exclamation-triangle"></i>
                        </span>
                    <?php } ?>
                </div>
            </div>
            <?php } ?>
            
            <div class="mt-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary" id="submitBtn">
                    <i class="fas fa-save me-2"></i>
                    <?php echo __('save'); ?>
                </button>
                <a href="?action=books" class="btn btn-secondary">
                    <i class="fas fa-times me-2"></i>
                    <?php echo __('cancel'); ?>
                </a>
                <?php if ('edit' === $action && $book && isset($book['id'])) { ?>
                <a href="../book_detail.php?id=<?php echo $book['id']; ?>" 
                   class="btn btn-info ms-auto"
                   target="_blank">
                    <i class="fas fa-eye me-2"></i>
                    <?php echo __('view'); ?>
                </a>
                <?php } ?>
            </div>
        </form>
    </div>
</div>

<script>
// Валидация года
const yearField = document.querySelector('input[name="year"]');
if (yearField) {
    yearField.addEventListener('input', function() {
        const year = parseInt(this.value);
        const currentYear = new Date().getFullYear();
        if (year > currentYear) {
            this.setCustomValidity('<?php echo __('admin_book_year_invalid'); ?>');
        } else if (year < 0) {
            this.setCustomValidity('<?php echo __('admin_book_year_negative'); ?>');
        } else {
            this.setCustomValidity('');
        }
    });
}




// ============================================
// АВТОЗАГРУЗКА МЕТАДАННЫХ ИЗ ФАЙЛА
// ============================================

async function autoFillMetadata(file) {
    const loadingDiv = document.getElementById('metadataLoading');
    const successDiv = document.getElementById('metadataSuccess');
    const errorDiv = document.getElementById('metadataError');
    const errorText = document.getElementById('metadataErrorText');
    const warningDiv = document.getElementById('duplicateWarning');

    successDiv.style.display = 'none';
    errorDiv.style.display = 'none';
    warningDiv.style.display = 'none';
    loadingDiv.style.display = 'block';

    const formData = new FormData();
    formData.append('book_file', file);

    try {
        // 1. Извлекаем метаданные + хеш одним запросом
        const response = await fetch('<?php echo $basePath; ?>/api/extract_metadata.php', {
            method: 'POST',
            body: formData,
        });

        const data = await response.json();

        if (!data.success) {
            errorText.textContent = data.message || '<?php echo addslashes(__('failed_extract_metadata')); ?>';
            errorDiv.style.display = 'block';
            return;
        }

        // 2. Заполняем поля
        const meta = data.metadata;
        let filled = 0;

        const fillField = (name, value) => {
            if (!value) return;
            const field = document.querySelector(`[name="${name}"]`);
            if (!field || field.value.trim()) return;
            field.value = value;
            filled++;
        };

        fillField('title',       meta.title);
        fillField('author',      meta.author);
        fillField('series',      meta.series);
        fillField('year',        meta.year);
        fillField('language',    meta.language);
        fillField('publisher',   meta.publisher);
        fillField('description', meta.description);

        // Жанр
        const genreSelect = document.getElementById('genreSelect');
        if (genreSelect && meta.genre) {
            const option = genreSelect.querySelector(`option[value="${meta.genre}"]`);
            if (option) {
                genreSelect.value = meta.genre;
                filled++;
            } else if (meta.genre_readable) {
                const newOption = document.createElement('option');
                newOption.value = meta.genre;
                newOption.textContent = meta.genre_readable;
                newOption.selected = true;
                genreSelect.appendChild(newOption);
                filled++;
            }
        }

        // Номер серии
        if (meta.series_number) {
            const numField = document.querySelector('[name="series_number"]');
            if (numField && !numField.value) {
                numField.value = meta.series_number;
                filled++;
            }
        }

        // Формат. Для ZIP-архива берём формат книги из ответа (book_extension).
        const formatSelect = document.querySelector('select[name="file_type"]');
        if (formatSelect) {
            const ext = data.book_extension
                ? String(data.book_extension).toLowerCase()
                : file.name.split('.').pop().toLowerCase();
            if (formatSelect.querySelector(`option[value="${ext}"]`)) {
                formatSelect.value = ext;
            }
        }

        // 3. Проверяем хеш на дубликат
        if (data.hash) {
            const dupResponse = await fetch('<?php echo $basePath; ?>/api/check_hash.php', {
                method: 'POST',
                body: new URLSearchParams({ hash: data.hash }),
            });
            const dupData = await dupResponse.json();

            if (dupData.success && dupData.exists) {
                showDuplicateWarning(dupData.book);
            }
        }

        // 4. Показываем результат
        if (filled > 0) {
            document.getElementById('metadataSuccessText').textContent =
                `<?php echo addslashes(__('fields_filled')); ?> ${filled}. <?php echo addslashes(__('check_correct_message')); ?>`;
            successDiv.style.display = 'block';
        }

    } catch (error) {
        console.error('Metadata extraction error:', error);
        errorText.textContent = '<?php echo addslashes(__('network_error')); ?> ' + error.message;
        errorDiv.style.display = 'block';
    } finally {
        loadingDiv.style.display = 'none';
    }
}

function showDuplicateWarning(book) {
    const warningDiv = document.getElementById('duplicateWarning');
    const warningContent = document.getElementById('duplicateWarningContent');

    const safeTitle  = escapeHtml(book.title || '<?php echo addslashes(__('untitled')); ?>');
    const safeAuthor = escapeHtml(book.author || '<?php echo addslashes(__('unknown')); ?>');

    warningContent.innerHTML = `
        <p class="mb-2"><strong><?php echo addslashes(__('book_already_in_library')); ?></strong></p>
        <div class="border rounded p-2 mb-2" style="background:#fff;">
            <a href="${book.url}" target="_blank" class="text-decoration-none fw-bold">${safeTitle}</a><br>
            <small class="text-muted">${safeAuthor}</small><br>
            <small class="text-muted">
                <?php echo addslashes(__('format')); ?> ${book.file_type} ·
                <?php echo addslashes(__('size')); ?> ${formatBytes(book.file_size)} ·
                <?php echo addslashes(__('added')); ?> ${book.added_date}
            </small>
        </div>
        <p class="mb-0 small text-muted">
<?php echo addslashes(__('save_messages')); ?>
        </p>
    `;

    warningDiv.style.display = 'block';
}

// Обновляем checkFileType — добавляем вызов автозаполнения
function checkFileType(input) {
    const allowedTypes = ['fb2', 'epub', 'pdf', 'txt', 'zip'];
    const file = input.files[0];
    const errorDiv = document.getElementById('fileTypeError');
    const submitBtn = document.getElementById('submitBtn');

    if (!file) return;

    // === СБРОС ТОЛЬКО ТЕКСТОВЫХ ПОЛЕЙ (файл не трогаем!) ===
    const fieldsToReset = [
        'title', 'author', 'series', 'series_number',
        'genre', 'year', 'language', 'publisher', 'description'
    ];

    fieldsToReset.forEach(name => {
        document.querySelectorAll(`[name="${name}"]`).forEach(field => {
            if (field.tagName === 'SELECT') {
                field.selectedIndex = 0;
            } else {
                field.value = '';
            }
        });
    });
    // ======================================

    // Прячем блоки уведомлений
    ['metadataLoading', 'metadataSuccess', 'metadataError',
     'duplicateWarning', 'fileTypeError'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.style.display = 'none';
    });

    // Удаляем старые AJAX-нотификации
    document.getElementById('notification-container')?.querySelectorAll('div').forEach(n => n.remove());

    const extension = file.name.split('.').pop().toLowerCase();

    if (!allowedTypes.includes(extension)) {
        errorDiv.textContent = '<?php echo __("admin_book_file_invalid"); ?>';
        errorDiv.style.display = 'block';
        submitBtn.disabled = true;
        input.value = '';
        return;
    }

    errorDiv.style.display = 'none';
    submitBtn.disabled = false;

    const formatSelect = document.querySelector('select[name="file_type"]');
    if (formatSelect) {
        formatSelect.value = extension;
    }

    if (['fb2', 'epub', 'zip'].includes(extension)) {
        autoFillMetadata(file);
    }
}



document.getElementById('bookForm')?.addEventListener('submit', async function(e) {
    e.preventDefault();

    // === ВАЛИДАЦИЯ ===
    const titleField = document.querySelector('input[name="title"]');
    if (!titleField.value.trim()) {
        alert('<?php echo __('admin_book_title_required_alert'); ?>');
        titleField.focus();
        return false;
    }

    <?php if ('add' === $action) { ?>
    const fileField = document.getElementById('bookFile');
    if (!fileField.files || fileField.files.length === 0) {
        alert('<?php echo __('admin_book_file_required'); ?>');
        fileField.focus();
        return false;
    }
    <?php } ?>

    // === AJAX ===
    const form = this;
    const submitBtn = document.getElementById('submitBtn');
    const originalHtml = submitBtn.innerHTML;

    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i><?php echo addslashes(__('saving')); ?>';

    try {
        const formData = new FormData(form);
        const response = await fetch('<?php echo $basePath; ?>/admin/index.php', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        // === ПРОВЕРКА, ЧТО ВЕРНУЛСЯ JSON ===
        const text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (err) {
            console.error('Server returned non-JSON:', text);
            showNotification('<?php echo addslashes(__('server_returned_messages')); ?>', 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalHtml;
            return;
        }

        if (data.success) {
            showNotification(data.message || '<?php echo addslashes(__('book_saved')); ?>', 'success');
            setTimeout(() => {
                window.location.href = data.redirect || '?action=books';
            }, 800);
        } else {
            showNotification(data.message || '<?php echo addslashes(__('save_error')); ?>', 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalHtml;
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    } catch (error) {
        console.error('Save error:', error);
        showNotification('<?php echo addslashes(__('network_error')); ?> ' + error.message, 'error');
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalHtml;
    }
});



function showNotification(message, type = 'info', duration = 5000) {
    // Контейнер
    let container = document.getElementById('notification-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'notification-container';
        container.style.cssText = `
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 99999;
            display: flex;
            flex-direction: column;
            gap: 10px;
            pointer-events: none;
            max-width: 500px;
        `;
        document.body.appendChild(container);
    }

    // Стили по типу
    const styles = {
        success: { bg: '#d4edda', border: '#c3e6cb', color: '#155724', icon: 'fa-check-circle' },
        error:   { bg: '#f8d7da', border: '#f5c6cb', color: '#721c24', icon: 'fa-exclamation-circle' },
        warning: { bg: '#fff3cd', border: '#ffeaa7', color: '#856404', icon: 'fa-exclamation-triangle' },
        info:    { bg: '#d1ecf1', border: '#bee5eb', color: '#0c5460', icon: 'fa-info-circle' },
    };
    const s = styles[type] || styles.info;

    // Элемент
    const notification = document.createElement('div');
    notification.style.cssText = `
        background: ${s.bg};
        border: 1px solid ${s.border};
        color: ${s.color};
        padding: 14px 18px;
        border-radius: 8px;
        box-shadow: 0 4px 15px rgba(0,0,0,0.15);
        display: flex;
        align-items: flex-start;
        gap: 12px;
        pointer-events: auto;
        animation: slideInRight 0.3s ease;
        font-size: 14px;
        line-height: 1.5;
    `;

    notification.innerHTML = `
        <i class="fas ${s.icon}" style="font-size: 20px; flex-shrink: 0; margin-top: 2px;"></i>
        <div style="flex-grow: 1; word-wrap: break-word;">${escapeHtml(message)}></div>
        <button type="button" class="btn-close" style="flex-shrink: 0; margin-left: 8px;"></button>
    `;

    // Закрытие
    const closeBtn = notification.querySelector('.btn-close');
    const dismiss = () => {
        notification.style.animation = 'slideOutRight 0.3s ease';
        setTimeout(() => notification.remove(), 300);
    };
    closeBtn.addEventListener('click', dismiss);

    container.appendChild(notification);

    // Автозакрытие
    if (duration > 0) {
        setTimeout(dismiss, duration);
    }
}

</script>

