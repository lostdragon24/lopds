<?php
// templates/admin/shelves.php

$shelves = $shelves ?? [];
$edit_shelf = $edit_shelf ?? null;
$fields = $fields ?? [];
$operators = $operators ?? [];
$sorts = $sorts ?? [];
$max_shelves = (int) ($max_shelves ?? 100);
$csrf_token = $csrf_token ?? '';
$message = $message ?? '';
$message_type = $message_type ?? '';

$basePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/');

$isEdit = is_array($edit_shelf) && !empty($edit_shelf);
?>
<h1 class="mb-4">
    <i class="fas fa-bookmark me-2 text-primary"></i>
    <?php echo __('admin_shelves_title'); ?>
</h1>

<div class="alert alert-info d-flex align-items-center">
    <i class="fas fa-circle-info me-2"></i>
    <div><?php echo __('admin_shelves_intro'); ?></div>
</div>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($message_type ?: 'info'); ?> alert-dismissible fade show">
        <i class="fas fa-<?php echo 'success' === $message_type ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- ============ ФОРМА ПОЛКИ (общая с «Мои полки») ============ -->
<div class="card shadow-sm mb-4">
    <div class="card-header d-flex align-items-center">
        <span class="me-auto">
            <i class="fas <?php echo $isEdit ? 'fa-edit' : 'fa-plus'; ?> me-2"></i>
            <?php echo $isEdit ? __('admin_shelves_edit') : __('admin_shelves_new'); ?>
        </span>
        <?php if ($isEdit): ?>
            <?php if (!empty($edit_shelf['user_fingerprint'])): ?>
                <span class="badge bg-secondary"><i class="fas fa-user me-1"></i><?php echo htmlspecialchars(mb_substr((string) $edit_shelf['user_fingerprint'], 0, 12)); ?></span>
            <?php else: ?>
                <span class="badge bg-info text-dark"><?php echo __('admin_shelves_owner_global'); ?></span>
            <?php endif; ?>
        <?php else: ?>
            <span class="badge bg-info text-dark"><?php echo __('admin_shelves_owner_global'); ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php
        $shelf = $edit_shelf;
$form_action = '?action=shelf_save';
$form_action_name = 'shelf_save';
$cancel_url = $isEdit ? '?action=shelves' : '';
include __DIR__ . '/../partials/shelf_form.php';
?>
    </div>
</div>

<!-- ============ СПИСОК ПОЛОК ============ -->
<div class="card shadow-sm">
    <div class="card-header">
        <i class="fas fa-list me-2"></i><?php echo __('admin_shelves_title'); ?>
        <span class="badge bg-secondary ms-2"><?php echo count($shelves); ?> / <?php echo (int) $max_shelves; ?></span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($shelves)): ?>
            <p class="text-muted text-center py-4 mb-0"><?php echo __('admin_shelves_empty'); ?></p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th><?php echo __('admin_shelves_col_title'); ?></th>
                            <th><?php echo __('admin_shelves_col_owner'); ?></th>
                            <th><?php echo __('admin_shelves_col_rules'); ?></th>
                            <th><?php echo __('admin_shelves_col_sort'); ?></th>
                            <th class="text-center"><?php echo __('admin_shelves_col_count'); ?></th>
                            <th class="text-center"><?php echo __('admin_shelves_col_home'); ?></th>
                            <th class="text-end"><?php echo __('admin_shelves_col_actions'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($shelves as $s):
                            $sid = (int) $s['id']; ?>
                            <tr>
                                <td><?php echo $sid; ?></td>
                                <td>
                                    <a href="<?php echo $basePath; ?>/shelf.php?id=<?php echo $sid; ?>"
                                       target="_blank" class="text-decoration-none">
                                        <i class="fas fa-bookmark me-1 text-primary"></i>
                                        <?php echo htmlspecialchars($s['title']); ?>
                                    </a>
                                </td>
                                <td class="small">
                                    <?php if (!empty($s['is_global'])): ?>
                                        <span class="badge bg-info text-dark"><?php echo __('admin_shelves_owner_global'); ?></span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary" title="<?php echo htmlspecialchars($s['user_fingerprint']); ?>">
                                            <i class="fas fa-user me-1"></i><?php echo htmlspecialchars(mb_substr((string) $s['user_fingerprint'], 0, 12)); ?>
                                        </span>
                                        <?php if (!empty($s['user_ip'])): ?>
                                            <span class="text-muted"><?php echo htmlspecialchars($s['user_ip']); ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted"><?php echo htmlspecialchars($s['rules_desc'] ?? ''); ?></td>
                                <td class="small"><?php echo htmlspecialchars($sorts[$s['sort_by']] ?? $s['sort_by']); ?></td>
                                <td class="text-center"><?php echo number_format((int) ($s['books_count'] ?? 0)); ?></td>
                                <td class="text-center">
                                    <?php if (!empty($s['show_on_home'])): ?>
                                        <i class="fas fa-check text-success"></i>
                                    <?php else: ?>
                                        <i class="fas fa-times text-muted"></i>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <a href="?action=shelves&edit=<?php echo $sid; ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <form method="post" action="?action=shelf_delete" class="d-inline"
                                          onsubmit="return confirm('<?php echo htmlspecialchars(__('admin_shelves_delete_confirm'), ENT_QUOTES); ?>');">
                                        <input type="hidden" name="action" value="shelf_delete">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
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
