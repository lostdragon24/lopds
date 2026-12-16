<?php
// templates/partials/shelf_form.php
//
// Конструктор правил «умной полки». Общий для админки и страницы «Мои полки».
//
// Ожидаемые переменные:
//   $shelf        array|null — редактируемая полка (id/title/sort_by/show_on_home/rules)
//   $fields       fieldMeta()
//   $operators    operatorMeta()
//   $sorts        sortOptions()
//   $csrf_token   string
//   $form_action  string — URL обработчика POST
//   $form_action_name string — необязательно: значение скрытого поля action
//   $cancel_url   string — необязательно (ссылка «Отмена»)
//   $submit_label string — необязательно

$shelf = $shelf ?? null;
$fields = $fields ?? [];
$operators = $operators ?? [];
$sorts = $sorts ?? [];
$csrf_token = $csrf_token ?? '';
$form_action = $form_action ?? '?action=shelf_save';
$form_action_name = $form_action_name ?? '';
$cancel_url = $cancel_url ?? '';
$submit_label = $submit_label ?? __('admin_shelves_save');

$isEdit = is_array($shelf) && !empty($shelf['id']);
$formId = $isEdit ? (int) $shelf['id'] : 0;
$formTitle = $isEdit ? (string) $shelf['title'] : '';
$formSort = $isEdit ? (string) $shelf['sort_by'] : 'new';
$formHome = $isEdit ? (int) $shelf['show_on_home'] : 1;
$formMatch = ($isEdit && 'any' === ($shelf['rules']['match'] ?? 'all')) ? 'any' : 'all';
$formConds = ($isEdit && !empty($shelf['rules']['conditions'])) ? $shelf['rules']['conditions'] : [];

$renderOpSelect = function (string $selected) use ($operators) {
    $html = '';
    foreach ($operators as $key => $meta) {
        $sel = ($key === $selected) ? ' selected' : '';
        $html .= '<option value="' . htmlspecialchars($key, ENT_QUOTES) . '"' . $sel . '>'
            . htmlspecialchars($meta['label']) . '</option>';
    }

    return $html;
};

$renderValueControl = function (string $field, $value) {
    if ('read_status' === $field) {
        $v = is_scalar($value) ? (string) $value : 'unread';
        $html = '<select name="value[]" class="form-select form-select-sm">';
        foreach (['unread' => __('shelf_status_unread'), 'read' => __('shelf_status_read')] as $k => $lbl) {
            $sel = ($k === $v) ? ' selected' : '';
            $html .= '<option value="' . $k . '"' . $sel . '>' . htmlspecialchars($lbl) . '</option>';
        }
        $html .= '</select>';

        return $html;
    }

    $v = is_array($value) ? implode(', ', $value) : (string) $value;
    $v = htmlspecialchars($v, ENT_QUOTES);

    return '<input type="text" name="value[]" class="form-control form-control-sm" value="' . $v . '"'
        . ' placeholder="' . htmlspecialchars(__('admin_shelves_value_hint'), ENT_QUOTES) . '">';
};
?>
<form method="post" action="<?php echo htmlspecialchars($form_action); ?>" class="shelf-form">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
    <input type="hidden" name="id" value="<?php echo (int) $formId; ?>">
    <?php if ('' !== $form_action_name): ?>
        <input type="hidden" name="action" value="<?php echo htmlspecialchars($form_action_name); ?>">
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-md-6">
            <label class="form-label"><?php echo __('admin_shelves_field_title'); ?></label>
            <input type="text" name="title" class="form-control" maxlength="255" required
                   value="<?php echo htmlspecialchars($formTitle, ENT_QUOTES); ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label"><?php echo __('admin_shelves_field_sort'); ?></label>
            <select name="sort_by" class="form-select">
                <?php foreach ($sorts as $sk => $sl): ?>
                    <option value="<?php echo htmlspecialchars($sk, ENT_QUOTES); ?>"
                        <?php echo $sk === $formSort ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($sl); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3 d-flex align-items-end">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="show_on_home" value="1"
                       id="showOnHome" <?php echo $formHome ? 'checked' : ''; ?>>
                <label class="form-check-label" for="showOnHome">
                    <?php echo __('admin_shelves_field_show_home'); ?>
                </label>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-2">
        <div class="col-md-3">
            <label class="form-label"><?php echo __('admin_shelves_match'); ?></label>
            <select name="match" class="form-select">
                <option value="all" <?php echo 'all' === $formMatch ? 'selected' : ''; ?>>
                    <?php echo __('admin_shelves_match_all'); ?>
                </option>
                <option value="any" <?php echo 'any' === $formMatch ? 'selected' : ''; ?>>
                    <?php echo __('admin_shelves_match_any'); ?>
                </option>
            </select>
        </div>
    </div>

    <div class="mb-2 fw-semibold small text-muted"><?php echo __('admin_shelves_conditions'); ?></div>
    <div id="shelfConditions">
        <?php foreach ($formConds as $cond):
            $cf = (string) ($cond['field'] ?? '');
            $co = (string) ($cond['op'] ?? '');
            $cv = $cond['value'] ?? ''; ?>
            <div class="shelf-cond row g-2 align-items-center mb-2">
                <div class="col-md-3">
                    <select name="field[]" class="form-select form-select-sm shelf-field">
                        <?php foreach ($fields as $fk => $fm): ?>
                            <option value="<?php echo htmlspecialchars($fk, ENT_QUOTES); ?>"
                                data-ops="<?php echo htmlspecialchars(implode(',', $fm['ops']), ENT_QUOTES); ?>"
                                <?php echo $fk === $cf ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($fm['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <select name="op[]" class="form-select form-select-sm shelf-op">
                        <?php echo $renderOpSelect($co); ?>
                    </select>
                </div>
                <div class="col-md-5 shelf-value-cell">
                    <?php echo $renderValueControl($cf, $cv); ?>
                </div>
                <div class="col-md-1 text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger shelf-cond-del"
                            title="<?php echo htmlspecialchars(__('admin_shelves_remove_condition'), ENT_QUOTES); ?>">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="shelfAddCond">
        <i class="fas fa-plus me-1"></i><?php echo __('admin_shelves_add_condition'); ?>
    </button>

    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary">
            <i class="fas fa-save me-1"></i><?php echo htmlspecialchars($submit_label); ?>
        </button>
        <?php if ('' !== $cancel_url): ?>
            <a href="<?php echo htmlspecialchars($cancel_url); ?>" class="btn btn-outline-secondary">
                <?php echo __('admin_shelves_cancel'); ?>
            </a>
        <?php endif; ?>
    </div>
</form>

<script>
(function () {
    var FIELDS = <?php echo json_encode(array_map(function ($f) {
        return ['ops' => $f['ops'], 'type' => $f['type']];
    }, $fields), JSON_UNESCAPED_UNICODE); ?>;
    var OPS = <?php echo json_encode(array_map(function ($o) {
        return $o['label'];
    }, $operators), JSON_UNESCAPED_UNICODE); ?>;
    var FIELD_LABEL = <?php echo json_encode(array_map(function ($f) {
        return $f['label'];
    }, $fields), JSON_UNESCAPED_UNICODE); ?>;
    var L_READ = <?php echo json_encode(__('shelf_status_read')); ?>;
    var L_UNREAD = <?php echo json_encode(__('shelf_status_unread')); ?>;
    var L_HINT = <?php echo json_encode(__('admin_shelves_value_hint')); ?>;
    var L_LIST = <?php echo json_encode(__('admin_shelves_list_hint')); ?>;
    var L_RANGE = <?php echo json_encode(__('admin_shelves_range_hint')); ?>;

    function opOptions(fieldKey, selected) {
        var meta = FIELDS[fieldKey] || { ops: [] };
        var html = '';
        for (var i = 0; i < meta.ops.length; i++) {
            var key = meta.ops[i];
            var sel = (key === selected) ? ' selected' : '';
            html += '<option value="' + key + '"' + sel + '>' + (OPS[key] || key) + '</option>';
        }
        return html;
    }

    function currentValue(cell) {
        var ctrl = cell.querySelector('[name="value[]"]');
        return ctrl ? ctrl.value : '';
    }

    function valueControl(fieldKey, op, value) {
        if (fieldKey === 'read_status') {
            var html = '<select name="value[]" class="form-select form-select-sm">';
            html += '<option value="unread"' + (value === 'read' ? '' : ' selected') + '>' + L_UNREAD + '</option>';
            html += '<option value="read"' + (value === 'read' ? ' selected' : '') + '>' + L_READ + '</option>';
            html += '</select>';
            return html;
        }
        var ph = L_HINT;
        if (op === 'in') ph = L_LIST;
        if (op === 'between') ph = L_RANGE;
        return '<input type="text" name="value[]" class="form-control form-control-sm" value="'
            + String(value).replace(/"/g, '&quot;') + '" placeholder="' + ph.replace(/"/g, '&quot;') + '">';
    }

    function syncRow(row, resetOp, resetValue) {
        var fieldSel = row.querySelector('.shelf-field');
        var opSel = row.querySelector('.shelf-op');
        var cell = row.querySelector('.shelf-value-cell');
        var fieldKey = fieldSel.value;
        var prevOp = resetOp ? '' : opSel.value;
        var prevVal = resetValue ? '' : currentValue(cell);

        opSel.innerHTML = opOptions(fieldKey, prevOp);
        if (!opSel.value) { opSel.selectedIndex = 0; }

        cell.innerHTML = valueControl(fieldKey, opSel.value, resetValue ? '' : prevVal);
    }

    function wireRow(row) {
        row.querySelector('.shelf-field').addEventListener('change', function () { syncRow(row, true, true); });
        row.querySelector('.shelf-op').addEventListener('change', function () {
            syncRow(row, false, false);
        });
        var del = row.querySelector('.shelf-cond-del');
        if (del) {
            del.addEventListener('click', function () { row.parentNode.removeChild(row); });
        }
    }

    var container = document.getElementById('shelfConditions');
    document.querySelectorAll('.shelf-form .shelf-cond').forEach(wireRow);

    var addBtn = document.getElementById('shelfAddCond');
    if (addBtn) {
        addBtn.addEventListener('click', function () {
            var row = document.createElement('div');
            row.className = 'shelf-cond row g-2 align-items-center mb-2';
            var fieldOpts = '';
            for (var k in FIELDS) {
                if (!FIELDS.hasOwnProperty(k)) continue;
                fieldOpts += '<option value="' + k + '">' + (FIELD_LABEL[k] || k) + '</option>';
            }
            row.innerHTML =
                '<div class="col-md-3"><select name="field[]" class="form-select form-select-sm shelf-field">'
                + fieldOpts + '</select></div>'
                + '<div class="col-md-3"><select name="op[]" class="form-select form-select-sm shelf-op"></select></div>'
                + '<div class="col-md-5 shelf-value-cell"></div>'
                + '<div class="col-md-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger shelf-cond-del">'
                + '<i class="fas fa-trash"></i></button></div>';
            container.appendChild(row);
            wireRow(row);
            syncRow(row, true, true);
        });
    }

    document.querySelectorAll('.shelf-form .shelf-cond').forEach(function (row) { syncRow(row, false, false); });
})();
</script>
