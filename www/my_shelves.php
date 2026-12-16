<?php

// my_shelves.php — «Мои полки»: пользователь создаёт собственные «умные
// полки» (динамические фильтры). Полка привязывается к fingerprint
// устройства; видеть/редактировать её может только владелец. Глобальные
// полки (созданные админом) показываются отдельным списком только для чтения.

require_once 'config/config.php';
require_once 'lib/Database.php';
require_once 'lib/BookHelper.php';
require_once 'lib/BookCard.php';
require_once 'lib/SmartShelves.php';
require_once 'init.php';

$db = Database::getInstance();
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');

$fingerprint = SmartShelves::currentFingerprint();
$userIp = $_SERVER['REMOTE_ADDR'] ?? '';

$mgr = new SmartShelves();
$mgr->ensureSchema();

// =====================================================================
// POST: создание / изменение / удаление собственной полки
// =====================================================================
if ('POST' === $_SERVER['REQUEST_METHOD']) {
    $postAction = (string) ($_POST['action'] ?? '');
    $redirect = $basePath . '/my_shelves.php';

    if (!in_array($postAction, ['shelf_save', 'shelf_delete', 'home_save', 'home_reset'], true)) {
        header('Location: ' . $redirect);
        exit;
    }

    if (!Config::validateCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        $_SESSION['message'] = __('error_csrf');
        $_SESSION['message_type'] = 'danger';
        header('Location: ' . $redirect);
        exit;
    }

    // ----- Выбор полок на главной (персонально, жёсткий предел) -----
    if ('home_save' === $postAction) {
        $ids = $_POST['home_ids'] ?? [];
        $ids = is_array($ids) ? $ids : [];
        $valid = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id <= 0 || in_array($id, $valid, true)) {
                continue;
            }
            $cand = $mgr->getShelf($id);
            if ($cand && $mgr->canView($cand, $fingerprint)) {
                $valid[] = $id;
            }
        }
        if (count($valid) > SmartShelves::HOME_SHELVES_MAX) {
            $valid = array_slice($valid, 0, SmartShelves::HOME_SHELVES_MAX);
            $_SESSION['message'] = sprintf(__('my_shelves_home_limit'), SmartShelves::HOME_SHELVES_MAX);
            $_SESSION['message_type'] = 'warning';
        } else {
            $_SESSION['message'] = __('my_shelves_home_saved');
            $_SESSION['message_type'] = 'success';
        }
        $mgr->setHomePrefs($fingerprint, $valid);
        header('Location: ' . $redirect);
        exit;
    }

    if ('home_reset' === $postAction) {
        $mgr->resetHomePrefs($fingerprint);
        $_SESSION['message'] = __('my_shelves_home_reset_done');
        $_SESSION['message_type'] = 'success';
        header('Location: ' . $redirect);
        exit;
    }

    if ('shelf_save' === $postAction) {
        $id = (int) ($_POST['id'] ?? 0);
        $title = (string) ($_POST['title'] ?? '');
        $sortBy = (string) ($_POST['sort_by'] ?? 'new');
        $showOnHome = !empty($_POST['show_on_home']);

        $fields = $_POST['field'] ?? [];
        $ops = $_POST['op'] ?? [];
        $vals = $_POST['value'] ?? [];
        $conds = [];
        if (is_array($fields)) {
            foreach (array_values($fields) as $i => $f) {
                $conds[] = [
                    'field' => (string) $f,
                    'op' => (string) ($ops[$i] ?? ''),
                    'value' => (string) ($vals[$i] ?? ''),
                ];
            }
        }
        $rules = ['match' => (string) ($_POST['match'] ?? 'all'), 'conditions' => $conds];

        // При редактировании полка должна принадлежать этому устройству.
        $allowed = true;
        if ($id > 0) {
            $existing = $mgr->getShelf($id);
            $allowed = $existing && $mgr->isOwner($existing, $fingerprint);
        }

        try {
            if (!$allowed) {
                throw new RuntimeException(__('my_shelves_error_forbidden'));
            }
            $savedId = $mgr->saveShelf($id, $title, $rules, $sortBy, $showOnHome, $fingerprint, $userIp);
            // Синхронизируем персональный выбор на главной с галочкой полки.
            $mgr->syncHomePrefForShelf($fingerprint, (int) $savedId, $showOnHome);
            $_SESSION['message'] = __('my_shelves_saved');
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ' . $redirect);
        exit;
    }

    // shelf_delete
    $id = (int) ($_POST['id'] ?? 0);
    try {
        $existing = $id > 0 ? $mgr->getShelf($id) : null;
        if (!$existing || !$mgr->isOwner($existing, $fingerprint)) {
            throw new RuntimeException(__('my_shelves_error_forbidden'));
        }
        $mgr->deleteShelf($id);
        $_SESSION['message'] = __('my_shelves_deleted');
        $_SESSION['message_type'] = 'success';
    } catch (Throwable $e) {
        $_SESSION['message'] = $e->getMessage();
        $_SESSION['message_type'] = 'danger';
    }

    header('Location: ' . $redirect);
    exit;
}

// =====================================================================
// GET
// =====================================================================
$myShelves = $mgr->listShelvesForUser($fingerprint);
$globalShelves = $mgr->listGlobalShelves(false);

// Персональный выбор полок для главной.
$homeMax = SmartShelves::HOME_SHELVES_MAX;
$homeSelected = $mgr->effectiveHomeShelfIds($fingerprint);
$homeCustomized = null !== $mgr->getHomePrefs($fingerprint);
$selectableHome = $mgr->listSelectableHomeShelves($fingerprint);
foreach ($selectableHome as &$sh) {
    $sh['rules_desc'] = $mgr->describeRules($sh['rules'] ?? []);
}
unset($sh);

$editShelf = null;
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
if ($editId > 0) {
    $candidate = $mgr->getShelf($editId);
    if ($candidate && $mgr->isOwner($candidate, $fingerprint)) {
        $editShelf = $candidate;
    }
}

$describe = function (array $s) use ($mgr) {
    $s['rules_desc'] = $mgr->describeRules($s['rules'] ?? []);
    try {
        $s['books_count'] = $mgr->countShelfBooksCached($s, SmartShelves::currentFingerprint());
    } catch (Throwable $e) {
        $s['books_count'] = 0;
    }

    return $s;
};
$myShelves = array_map($describe, $myShelves);
if (null !== $editShelf) {
    $editShelf = $describe($editShelf);
}

$message = $_SESSION['message'] ?? '';
$messageType = $_SESSION['message_type'] ?? 'info';
unset($_SESSION['message'], $_SESSION['message_type']);

$csrfToken = Config::getCsrfToken();
$csrf_token = $csrfToken;
$fields = SmartShelves::fieldMeta();
$operators = SmartShelves::operatorMeta();
$sorts = SmartShelves::sortOptions();

require 'templates/header.php';
?>
<nav aria-label="breadcrumb" class="mt-2">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?php echo $basePath; ?>/"><?php echo __('home'); ?></a></li>
        <li class="breadcrumb-item active" aria-current="page"><?php echo __('my_shelves_title'); ?></li>
    </ol>
</nav>

<h1 class="h3 mb-3"><i class="fas fa-bookmark me-2 text-primary"></i><?php echo __('my_shelves_title'); ?></h1>

<p class="text-muted"><?php echo __('my_shelves_intro'); ?></p>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($messageType ?: 'info'); ?> alert-dismissible fade show">
        <i class="fas fa-<?php echo 'success' === $messageType ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="row g-4">
    <!-- ============ КОНСТРУКТОР ============ -->
    <div class="col-lg-5">
        <div class="card shadow-sm mb-4">
            <div class="card-header">
                <i class="fas <?php echo $editShelf ? 'fa-edit' : 'fa-plus'; ?> me-2"></i>
                <?php echo $editShelf ? __('my_shelves_edit') : __('my_shelves_new'); ?>
                <?php if ($editShelf): ?>
                    <span class="badge bg-secondary ms-2"><?php echo (int) $editShelf['id']; ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php
                $shelf = $editShelf;
$form_action = $basePath . '/my_shelves.php';
$form_action_name = 'shelf_save';
$cancel_url = $editShelf ? $basePath . '/my_shelves.php' : '';
include __DIR__ . '/templates/partials/shelf_form.php';
?>
            </div>
        </div>
    </div>

    <!-- ============ СПИСОК ============ -->
    <div class="col-lg-7">
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span class="me-auto">
                    <i class="fas fa-house me-2"></i><?php echo __('my_shelves_home_title'); ?>
                </span>
                <span class="badge bg-secondary" id="homeCount"><?php echo count($homeSelected); ?> / <?php echo $homeMax; ?></span>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3"><?php echo sprintf(__('my_shelves_home_hint'), $homeMax); ?></p>
                <?php if (empty($selectableHome)): ?>
                    <p class="text-muted mb-0"><?php echo __('my_shelves_home_empty'); ?></p>
                <?php else: ?>
                    <form method="post" action="<?php echo $basePath; ?>/my_shelves.php" id="homeForm">
                        <input type="hidden" name="action" value="home_save">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        <div class="list-group list-group-flush mb-3">
                            <?php foreach ($selectableHome as $sh):
                                $hsid = (int) $sh['id'];
                                $isGlobal = $mgr->isGlobal($sh);
                                $checked = in_array($hsid, $homeSelected, true); ?>
                                <label class="list-group-item d-flex align-items-center gap-2 px-0" for="home_<?php echo $hsid; ?>">
                                    <span class="form-check form-switch mb-0">
                                        <input class="form-check-input home-toggle" type="checkbox" role="switch"
                                               name="home_ids[]" value="<?php echo $hsid; ?>" id="home_<?php echo $hsid; ?>"
                                               <?php echo $checked ? 'checked' : ''; ?>>
                                    </span>
                                    <span class="me-auto text-truncate">
                                        <i class="fas fa-bookmark me-1 <?php echo $isGlobal ? 'text-info' : 'text-primary'; ?>"></i>
                                        <?php echo htmlspecialchars($sh['title']); ?>
                                        <?php if ($isGlobal): ?>
                                            <span class="badge bg-info text-dark ms-1"><?php echo __('admin_shelves_owner_global'); ?></span>
                                        <?php endif; ?>
                                    </span>
                                    <small class="text-muted d-none d-md-inline text-truncate" style="max-width: 40%;">
                                        <?php echo htmlspecialchars($sh['rules_desc']); ?>
                                    </small>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="fas fa-save me-1"></i><?php echo __('my_shelves_home_save'); ?>
                            </button>
                            <?php if ($homeCustomized): ?>
                                <button type="submit" form="homeResetForm" class="btn btn-sm btn-outline-secondary">
                                    <i class="fas fa-rotate-left me-1"></i><?php echo __('my_shelves_home_reset'); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php if ($homeCustomized): ?>
                        <form method="post" action="<?php echo $basePath; ?>/my_shelves.php" id="homeResetForm" class="d-none">
                            <input type="hidden" name="action" value="home_reset">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex align-items-center">
                <span class="me-auto">
                    <i class="fas fa-user me-2"></i><?php echo __('my_shelves_mine'); ?>
                </span>
                <span class="badge bg-secondary"><?php echo count($myShelves); ?> / <?php echo SmartShelves::MAX_PER_USER; ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($myShelves)): ?>
                    <p class="text-muted text-center py-4 mb-0"><?php echo __('my_shelves_empty'); ?></p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th><?php echo __('admin_shelves_col_title'); ?></th>
                                    <th><?php echo __('admin_shelves_col_rules'); ?></th>
                                    <th class="text-center"><?php echo __('admin_shelves_col_count'); ?></th>
                                    <th class="text-center"><?php echo __('admin_shelves_col_home'); ?></th>
                                    <th class="text-end"><?php echo __('admin_shelves_col_actions'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myShelves as $s): $sid = (int) $s['id']; ?>
                                    <tr>
                                        <td>
                                            <a href="<?php echo $basePath; ?>/shelf.php?id=<?php echo $sid; ?>"
                                               class="text-decoration-none">
                                                <i class="fas fa-bookmark me-1 text-primary"></i>
                                                <?php echo htmlspecialchars($s['title']); ?>
                                            </a>
                                        </td>
                                        <td class="small text-muted"><?php echo htmlspecialchars($s['rules_desc'] ?? ''); ?></td>
                                        <td class="text-center"><?php echo number_format((int) ($s['books_count'] ?? 0)); ?></td>
                                        <td class="text-center">
                                            <?php if (!empty($s['show_on_home'])): ?>
                                                <i class="fas fa-check text-success"></i>
                                            <?php else: ?>
                                                <i class="fas fa-times text-muted"></i>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <a href="<?php echo $basePath; ?>/my_shelves.php?edit=<?php echo $sid; ?>"
                                               class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            <form method="post" action="<?php echo $basePath; ?>/my_shelves.php" class="d-inline"
                                                  onsubmit="return confirm('<?php echo htmlspecialchars(__('my_shelves_delete_confirm'), ENT_QUOTES); ?>');">
                                                <input type="hidden" name="action" value="shelf_delete">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                <input type="hidden" name="id" value="<?php echo $sid; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-header">
                <i class="fas fa-globe me-2"></i><?php echo __('my_shelves_global'); ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($globalShelves)): ?>
                    <p class="text-muted text-center py-4 mb-0"><?php echo __('my_shelves_no_global'); ?></p>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($globalShelves as $s): ?>
                            <li class="list-group-item d-flex align-items-center">
                                <a href="<?php echo $basePath; ?>/shelf.php?id=<?php echo (int) $s['id']; ?>"
                                   class="text-decoration-none me-auto">
                                    <i class="fas fa-bookmark me-1 text-primary"></i>
                                    <?php echo htmlspecialchars($s['title']); ?>
                                </a>
                                <small class="text-muted"><?php echo htmlspecialchars($mgr->describeRules($s['rules'] ?? [])); ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var MAX = <?php echo (int) $homeMax; ?>;
    var boxes = Array.prototype.slice.call(document.querySelectorAll('.home-toggle'));
    var counter = document.getElementById('homeCount');
    if (!boxes.length) return;

    function refresh() {
        var checked = boxes.filter(function (b) { return b.checked; }).length;
        boxes.forEach(function (b) {
            if (!b.checked) { b.disabled = checked >= MAX; }
        });
        if (counter) { counter.textContent = checked + ' / ' + MAX; }
    }

    boxes.forEach(function (b) {
        b.addEventListener('change', function () {
            if (b.checked) {
                var checked = boxes.filter(function (x) { return x.checked; });
                if (checked.length > MAX) {
                    b.checked = false;
                    alert(<?php echo json_encode(__('my_shelves_home_limit')); ?>.replace('%d', MAX));
                }
            }
            refresh();
        });
    });

    refresh();
})();
</script>

<?php require 'templates/footer.php'; ?>
