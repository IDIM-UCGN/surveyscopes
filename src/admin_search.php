<?php

declare(strict_types=1);

/*
 * The administration search: one text, three kinds of result, each shown as its own group on
 * admin/search. Members and surveys are looked up in the database (Members::listAll() /
 * Members::countAll() and Surveys::search(), which share db_like_contains()); administration
 * pages and settings are matched against their names in the current language.
 */

/** How many results of one kind the search page lists (the rest is reached through "show all"). */
const SS_SEARCH_LIMIT = 8;

/**
 * Where an admin can go without opening a record: [label keys, route, query]. The first label is
 * the name shown; the others are words that also find it (what is on that page).
 */
const SS_ADMIN_DESTINATIONS = [
    [['pages.page.front', 'admin.nav.website'], 'admin/pages', ['page' => 'front']],
    [['pages.page.imprint', 'admin.nav.website'], 'admin/pages', ['page' => 'imprint']],
    [['pages.page.privacy', 'admin.nav.website'], 'admin/pages', ['page' => 'privacy']],
    [['admin.nav.website', 'settings.site_name', 'settings.logo', 'settings.color_scheme', 'settings.mail_from', 'settings.surveys_page'], 'admin/settings', []],
    [['members.title'], 'admin/members', []],
    [['members.add_title'], 'admin/member-add', []],
    [['survey.list_title'], 'admin/surveys', []],
    [['survey.add_title'], 'admin/survey-add', []],
    [['change.title'], 'password-change', []],
];

/** The administration pages and settings whose name (or a word on the page) contains $term. */
function admin_search_destinations(string $term): array
{
    $needle = mb_strtolower($term, 'UTF-8');
    $found = [];
    foreach (SS_ADMIN_DESTINATIONS as [$labels, $route, $query]) {
        foreach ($labels as $key) {
            if (str_contains(mb_strtolower(tr($key), 'UTF-8'), $needle)) {
                $found[] = ['label' => tr($labels[0]), 'route' => $route, 'query' => $query];
                break;
            }
        }
    }
    return $found;
}

/**
 * Everything the search finds for $term: ['members' => ['total', 'items'], 'surveys' => [...],
 * 'destinations' => list]. An empty term finds nothing.
 */
function admin_search(string $term): array
{
    $term = mb_substr(trim($term), 0, 100, 'UTF-8');
    if ($term === '') {
        return ['members' => ['total' => 0, 'items' => []], 'surveys' => ['total' => 0, 'items' => []], 'destinations' => []];
    }
    return [
        'members' => ['total' => Members::countAll($term), 'items' => Members::listAll($term, 1, SS_SEARCH_LIMIT)],
        'surveys' => Surveys::search($term, SS_SEARCH_LIMIT),
        'destinations' => admin_search_destinations($term),
    ];
}