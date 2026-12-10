<?php

declare(strict_types=1);

/** @var string $searchTerm @var array{members: array, surveys: array, destinations: list<array>} $found */
$none = $found['members']['items'] === [] && $found['surveys']['items'] === [] && $found['destinations'] === [];
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('search.title') ?></h1>
<?php if ($searchTerm === ''): ?>
    <p class="admin-sub"><?= t('search.empty_query') ?></p>
<?php else: ?>
    <p class="admin-sub"><?= t('search.results_for', ['{term}' => $searchTerm]) ?></p>
<?php if ($none): ?>
    <div class="empty-state"><?= t('search.none') ?></div>
<?php endif; ?>
<?php if ($found['members']['items'] !== []): ?>
    <section class="mb-4" aria-labelledby="search-members">
        <h2 class="h6 fw-semibold" id="search-members"><?= t('search.members') ?> <span class="text-body-secondary fw-normal">(<?= (int) $found['members']['total'] ?>)</span></h2>
        <ul class="list-group">
<?php foreach ($found['members']['items'] as $member): ?>
            <li class="list-group-item d-flex justify-content-between align-items-center">
                <a href="<?= e(url('admin/member') . '?id=' . (int) $member['id']) ?>"><?= e((string) ($member['display_name'] ?? '')) !== '' ? e((string) $member['display_name']) : e((string) $member['email']) ?></a>
                <span class="small text-body-secondary"><?= e((string) $member['email']) ?></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php if ($found['members']['total'] > count($found['members']['items'])): ?>
        <p class="mt-2 mb-0"><a href="<?= e(url('admin/members') . '?q=' . rawurlencode($searchTerm)) ?>"><?= t('search.show_all', ['{count}' => (string) $found['members']['total']]) ?></a></p>
<?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($found['surveys']['items'] !== []): ?>
    <section class="mb-4" aria-labelledby="search-surveys">
        <h2 class="h6 fw-semibold" id="search-surveys"><?= t('search.surveys') ?> <span class="text-body-secondary fw-normal">(<?= (int) $found['surveys']['total'] ?>)</span></h2>
        <ul class="list-group">
<?php foreach ($found['surveys']['items'] as $survey): ?>
            <li class="list-group-item d-flex justify-content-between align-items-center">
                <a href="<?= e(url('admin/survey-edit') . '?id=' . (int) $survey['id']) ?>"><?= e((string) ($survey['title'] ?? $survey['slug'])) ?></a>
                <span class="small text-body-secondary"><?= t('survey.status.' . (string) $survey['status']) ?> · <?= e((string) $survey['slug']) ?></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php if ($found['surveys']['total'] > count($found['surveys']['items'])): ?>
        <p class="mt-2 mb-0"><a href="<?= e(url('admin/surveys')) ?>"><?= t('search.show_all_surveys', ['{count}' => (string) $found['surveys']['total']]) ?></a></p>
<?php endif; ?>
    </section>
<?php endif; ?>
<?php if ($found['destinations'] !== []): ?>
    <section class="mb-4" aria-labelledby="search-pages">
        <h2 class="h6 fw-semibold" id="search-pages"><?= t('search.pages') ?></h2>
        <ul class="list-group">
<?php foreach ($found['destinations'] as $destination): ?>
            <li class="list-group-item"><a href="<?= e(url($destination['route']) . ($destination['query'] === [] ? '' : '?' . http_build_query($destination['query']))) ?>"><?= e($destination['label']) ?></a></li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php endif; ?>
</main>