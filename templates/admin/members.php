<?php

declare(strict_types=1);

/**
 * @var list<array> $members @var string $search @var int $total @var int $page @var int $pages
 * @var ?string $error @var ?string $notice
 */
$link = static function (int $toPage) use ($search): string {
    $query = array_filter(['q' => $search, 'page' => $toPage > 1 ? (string) $toPage : ''], static fn (string $v): bool => $v !== '');
    return url('admin/members') . ($query !== [] ? '?' . http_build_query($query) : '');
};
$yesNo = static fn (bool $value): string => t($value ? 'admin.yes' : 'admin.no');
?>
<main class="container py-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="display-6 fw-bold mb-0"><?= t('members.title') ?></h1>
        <a class="btn btn-primary" href="<?= e(url('admin/member-add')) ?>"><?= t('members.add') ?></a>
    </div>
<?php if ($notice !== null): ?>
    <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>

    <form class="row g-2 mb-3" method="get" action="<?= e(url('admin/members')) ?>">
        <div class="col-sm-8 col-md-6">
            <label class="visually-hidden" for="members-q"><?= t('members.search') ?></label>
            <input class="form-control" type="search" id="members-q" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="<?= t('members.search') ?>">
        </div>
        <div class="col-auto">
            <button class="btn btn-outline-secondary" type="submit"><?= t('members.search_button') ?></button>
<?php if ($search !== ''): ?>
            <a class="btn btn-link" href="<?= e(url('admin/members')) ?>"><?= t('members.search_reset') ?></a>
<?php endif; ?>
        </div>
    </form>

<?php if ($members === []): ?>
    <p><?= t('members.none') ?></p>
<?php else: ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col"><?= t('members.col_name') ?></th>
                    <th scope="col"><?= t('members.col_email') ?></th>
                    <th scope="col"><?= t('members.col_state') ?></th>
                    <th scope="col"><?= t('members.col_admin') ?></th>
                    <th scope="col"><?= t('members.col_surveys') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= t('members.open') ?></span></th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($members as $member):
    // An admin flag without an account: somebody was made admin but has not registered yet.
    $pending = $member['is_admin'] && !$member['has_account'];
    ?>
                <tr<?= $pending ? ' class="table-warning"' : '' ?>>
                    <td><?= e((string) ($member['display_name'] ?? '')) ?: '–' ?></td>
                    <td><?= e((string) $member['email']) ?></td>
                    <td>
                        <?= t('members.state.' . (string) $member['state']) ?>
<?php if ($pending): ?>
                        <span class="badge text-bg-warning"><?= t('members.pending_admin') ?></span>
<?php endif; ?>
                    </td>
                    <td><?= $yesNo($member['is_admin']) ?></td>
                    <td><?= $yesNo($member['create_surveys_allowed']) ?></td>
                    <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="<?= e(url('admin/member') . '?id=' . (int) $member['id']) ?>"><?= t('members.open') ?></a></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

    <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2" aria-label="<?= t('members.title') ?>">
        <span class="text-muted"><?= t('members.count', ['{count}' => (string) $total, '{page}' => (string) $page, '{pages}' => (string) $pages]) ?></span>
        <span>
<?php if ($page > 1): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e($link($page - 1)) ?>"><?= t('members.prev') ?></a>
<?php endif; ?>
<?php if ($page < $pages): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e($link($page + 1)) ?>"><?= t('members.next') ?></a>
<?php endif; ?>
        </span>
    </nav>

    <p class="mt-4"><a href="<?= e(url('admin')) ?>"><?= t('admin.title') ?></a></p>
</main>
