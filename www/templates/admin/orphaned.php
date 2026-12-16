<?php
// templates/admin/orphaned.php
$tab = $tab ?? 'files';
$entries = $entries ?? [];
$stats = $stats ?? [];
$archive_analytics = $archive_analytics ?? ['rows' => [], 'summary' => [], 'total_archives' => 0, 'problem_archives' => 0];
$csrf_token = $csrf_token ?? '';
$message = $message ?? '';
$message_type = $message_type ?? '';

$archive_rows = $archive_analytics['rows'] ?? [];
$archive_summary = $archive_analytics['summary'] ?? [];
?>
<h1 class="mb-4">
    <i class="fas fa-file-export me-2 text-primary"></i>
    <?php echo __('orphaned_title'); ?>
</h1>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?php echo htmlspecialchars($message_type ?: 'info'); ?> alert-dismissible fade show">
        <i class="fas fa-<?php echo 'success' === $message_type ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<div class="row mb-4">
    <div class="col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-primary"><?php echo number_format((int) ($stats['count'] ?? 0)); ?></h2>
                <p class="text-muted mb-0"><?php echo __('orphaned_stat_count'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-info"><?php echo htmlspecialchars((string) ($stats['total_size_fmt'] ?? '0 B')); ?></h2>
                <p class="text-muted mb-0"><?php echo __('orphaned_stat_size'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-warning"><?php echo number_format((int) ($stats['expired'] ?? 0)); ?></h2>
                <p class="text-muted mb-0"><?php echo __('orphaned_stat_expired'); ?></p>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h2 class="text-secondary"><?php echo number_format((int) ($stats['retention_days'] ?? 0)); ?></h2>
                <p class="text-muted mb-0"><?php echo __('orphaned_stat_retention'); ?></p>
            </div>
        </div>
    </div>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <ul class="nav nav-pills">
        <li class="nav-item">
            <a class="nav-link <?php echo 'files' === $tab ? 'active' : ''; ?>" href="?action=orphaned&u=files">
                <i class="fas fa-box-archive me-1"></i><?php echo __('orphaned_tab_files'); ?>
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo 'archives' === $tab ? 'active' : ''; ?>" href="?action=orphaned&u=archives">
                <i class="fas fa-file-zipper me-1"></i><?php echo __('orphaned_tab_archives'); ?>
            </a>
        </li>
    </ul>

    <?php if ('files' === $tab && !empty($stats['expired'])): ?>
<form method="post" action="?action=orphaned_purge" class="m-0">
    <input type="hidden" name="action" value="orphaned_purge">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
    <button type="submit" class="btn btn-outline-danger"
            onclick="return confirm(<?php echo json_encode(__('orphaned_confirm_purge')); ?>);">
        <i class="fas fa-broom me-1"></i>
        <?php echo sprintf(__('orphaned_purge_btn'), (int) $stats['expired']); ?>
    </button>
</form>
    <?php endif; ?>
</div>

<p class="text-muted small">
    <i class="fas fa-folder me-1"></i><?php echo htmlspecialchars((string) ($stats['dir'] ?? '')); ?>
</p>

<?php if ('files' === $tab): ?>
    <?php if (empty($entries)): ?>
        <div class="alert alert-secondary"><i class="fas fa-check me-2"></i><?php echo __('orphaned_empty'); ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th><?php echo __('orphaned_col_book'); ?></th>
                    <th><?php echo __('orphaned_col_file'); ?></th>
                    <th><?php echo __('orphaned_col_size'); ?></th>
                    <th><?php echo __('orphaned_col_reason'); ?></th>
                    <th><?php echo __('orphaned_col_date'); ?></th>
                    <th><?php echo __('orphaned_col_expires'); ?></th>
                    <th class="text-end"><?php echo __('orphaned_col_actions'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($entries as $entry): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?php echo htmlspecialchars((string) ($entry['title'] ?? '')); ?></div>
                            <div class="text-muted small"><?php echo htmlspecialchars((string) ($entry['author'] ?? '')); ?></div>
                            <?php if (!empty($entry['book_id'])): ?>
                                <span class="badge bg-light text-dark">#<?php echo (int) $entry['book_id']; ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="small text-break">
                            <?php echo htmlspecialchars((string) ($entry['orphaned_name'] ?? '')); ?>
                            <?php if (empty($entry['exists'])): ?>
                                <span class="badge bg-danger"><?php echo __('orphaned_file_missing'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap"><?php echo htmlspecialchars((string) ($entry['size_fmt'] ?? '')); ?></td>
                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars((string) ($entry['reason'] ?? '')); ?></span></td>
                        <td class="text-nowrap small">
                            <?php echo !empty($entry['quarantined_at']) ? htmlspecialchars(date('d.m.Y H:i', strtotime((string) $entry['quarantined_at']))) : ''; ?>
                        </td>
                        <td class="text-nowrap small <?php echo !empty($entry['is_expired']) ? 'text-danger' : ''; ?>">
                            <?php echo !empty($entry['expires_at']) ? htmlspecialchars(date('d.m.Y', strtotime((string) $entry['expires_at']))) : ''; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <form method="post" action="?action=orphaned_restore" class="d-inline">
    <input type="hidden" name="action" value="orphaned_restore">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
    <input type="hidden" name="entry_id" value="<?php echo htmlspecialchars((string) ($entry['entry_id'] ?? '')); ?>">
    <button type="submit" class="btn btn-sm btn-outline-success" title="<?php echo __('orphaned_restore'); ?>">
        <i class="fas fa-rotate-left"></i>
    </button>
</form>
<form method="post" action="?action=orphaned_delete" class="d-inline"
      onsubmit="return confirm(<?php echo json_encode(__('orphaned_confirm_delete')); ?>);">
    <input type="hidden" name="action" value="orphaned_delete">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
    <input type="hidden" name="entry_id" value="<?php echo htmlspecialchars((string) ($entry['entry_id'] ?? '')); ?>">
    <button type="submit" class="btn btn-sm btn-outline-danger" title="<?php echo __('orphaned_delete'); ?>">
        <i class="fas fa-trash"></i>
    </button>
</form>


                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <small class="text-muted d-block mt-1">
    <i class="fas fa-info-circle me-1"></i>
    <?php echo __('orphaned_after_restore_hint'); ?>
</small>


        </div>
    <?php endif; ?>
<?php else: ?>
    <div class="alert alert-info">
        <i class="fas fa-circle-info me-2"></i><?php echo __('orphaned_archives_hint'); ?>
    </div>

    <div class="row mb-3">
        <div class="col-md-4">
            <div class="card text-center shadow-sm">
                <div class="card-body">
                    <h3 class="text-primary mb-0"><?php echo number_format((int) ($archive_analytics['total_archives'] ?? 0)); ?></h3>
                    <p class="text-muted mb-0"><?php echo __('orphaned_arch_total'); ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card text-center shadow-sm">
                <div class="card-body">
                    <h3 class="text-warning mb-0"><?php echo number_format((int) ($archive_analytics['problem_archives'] ?? 0)); ?></h3>
                    <p class="text-muted mb-0"><?php echo __('orphaned_arch_problem'); ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card text-center shadow-sm">
                <div class="card-body">
                    <h3 class="text-danger mb-0"><?php echo number_format((int) ($archive_summary['diff'] ?? 0)); ?></h3>
                    <p class="text-muted mb-0"><?php echo __('orphaned_arch_diff'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <?php if (empty($archive_rows)): ?>
        <div class="alert alert-secondary"><i class="fas fa-check me-2"></i><?php echo __('orphaned_arch_ok'); ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th><?php echo __('orphaned_arch_col_archive'); ?></th>
                    <th class="text-end"><?php echo __('orphaned_arch_col_in_archive'); ?></th>
                    <th class="text-end"><?php echo __('orphaned_arch_col_in_db'); ?></th>
                    <th class="text-end"><?php echo __('orphaned_arch_col_diff'); ?></th>
                    <th class="text-end"><?php echo __('orphaned_col_size'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($archive_rows as $row): ?>
                    <tr>
                        <td class="text-break small"><?php echo htmlspecialchars((string) ($row['archive_path'] ?? '')); ?></td>
                        <td class="text-end"><?php echo number_format((int) ($row['in_archive'] ?? 0)); ?></td>
                        <td class="text-end"><?php echo number_format((int) ($row['in_db'] ?? 0)); ?></td>
                        <td class="text-end fw-semibold text-danger"><?php echo number_format((int) ($row['diff'] ?? 0)); ?></td>
                        <td class="text-end text-nowrap"><?php echo htmlspecialchars(\BookQuarantine::formatBytes((int) ($row['total_size'] ?? 0))); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
