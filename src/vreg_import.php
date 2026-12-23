<?php

declare(strict_types=1);

/*
 * Import of the V-reg (VACCELERATE Volunteer Registry) codebook, a structural export of the source system
 * (ClinicalSurveys.net): pages, questions, variables and coded option lists. NOT response data.
 *
 * Three steps, the first two without a database (tools/import-vreg.php --dry-run stops after them):
 *   vreg_parse()   the export text -> pages with questions, variables and options, exactly as written
 *   vreg_plan()    -> what to create: pages, our questions (type, required, dropdown, prompt, options, key)
 *   vreg_create()  -> one new draft survey in one transaction
 *
 * The export has four line shapes (tab separated, blocks separated by blank lines):
 *   5.1.1 Page: title (PGID 59177)                       a page (its number says where it sits in the tree)
 *   question text (q_499973 - Type 141)                  a question (the text may be empty)
 *   v_10<TAB>v_7<TAB>varchar<TAB>Name                    a variable: id, clean name, data type, label
 *   <TAB><TAB>1<TAB>Female                               an option of the variable above: code, label
 * Any other line is an error (nothing is guessed).
 *
 * What the export does NOT contain: routing conditions, required flags, validation limits, the display order of
 * options. This import therefore makes a flat, unconditional survey (no rules), everything optional except the
 * mandatory consents below, and keeps the options in the order of the file.
 */

/** Question types of the source (the "Type" in the question header). */
const VREG_SINGLE_CHOICE = 111;
const VREG_CHECKBOXES = 121;
const VREG_DROPDOWN = 131;
const VREG_TEXT_LINE = 141;
const VREG_TEXT_BLOB = 142;
const VREG_COMPOUND = 361;
const VREG_HIDDEN = 911;

/** Source variables that are not imported (bookkeeping, or not a question of this survey): id => why. */
const VREG_EXCLUDED_VARIABLES = [
    2 => 'language: the language of a survey is the language of the page, not an answer',
    3 => 'welcome page (no options: only text)',
    135 => '"Excluded": a flag of the source system',
    167 => 'IsSaved (type 911)',
    172 => 'IsSaved_Child (type 911)',
];
/** The questions of these checkbox blocks are consents that must ALL be given: one required question each. */
const VREG_MANDATORY_BLOCKS = [500109, 500029];
/** Single-option declarations that are required too (the custodian's declaration of the child's registration). */
const VREG_REQUIRED_VARIABLES = [66];
/** A checkbox block without a text of its own gets one here (the export has none; this wording is ours). */
const VREG_BLOCK_PROMPTS = [499972 => 'Participation and contact consents', 500068 => 'Participation and contact consents'];
/** Year-of-birth lists, extended to the current year: variable id => true. */
const VREG_BIRTH_YEAR_VARIABLES = [14 => true, 81 => true];
/** A choice question with more options than this is shown as a dropdown. */
const VREG_DROPDOWN_ABOVE = 12;

/**
 * Parse the export.
 *
 * @return array{title: string, project: string, pages: list<array{number: string, title: string, pgid: int, questions: list<array{qid: int, type: int, text: string, variables: list<array{id: int, name: string, datatype: string, label: string, options: list<array{code: string, label: string}>}>}>}>}
 * @throws RuntimeException with the line number if a line cannot be placed
 */
function vreg_parse(string $text): array
{
    $text = preg_replace('/\A\xEF\xBB\xBF/', '', $text) ?? $text;
    if (!mb_check_encoding($text, 'UTF-8')) {
        throw new RuntimeException('The codebook is not UTF-8.');
    }
    $title = '';
    $project = '';
    $pages = [];
    $page = null;
    $question = null;
    $variable = null;
    $flush = static function () use (&$pages, &$page, &$question, &$variable): void {
        if ($variable !== null && $question !== null) {
            $question['variables'][] = $variable;
        }
        if ($question !== null && $page !== null) {
            $page['questions'][] = $question;
        }
        $variable = null;
        $question = null;
    };
    foreach (preg_split('/\r\n|\n|\r/', $text) as $i => $line) {
        $n = $i + 1;
        if (trim($line) === '') {
            continue;
        }
        if ($title === '' && $page === null && preg_match('/\A(Project ID|Survey URL|Date)\t/', $line) !== 1) {
            $title = trim($line);
            continue;
        }
        if (preg_match('/\AProject ID\t(.*)\z/', $line, $m) === 1) {
            $project = trim($m[1]);
            continue;
        }
        if (preg_match('/\A(Survey URL|Date)\t/', $line) === 1 && $page === null) {
            continue;
        }
        if (preg_match('/\A(\d+(?:\.\d+)*) Page: (.*) \(PGID (\d+)\)\z/', $line, $m) === 1) {
            $flush();
            if ($page !== null) {
                $pages[] = $page;
            }
            $page = ['number' => $m[1], 'title' => trim($m[2]), 'pgid' => (int) $m[3], 'questions' => []];
            continue;
        }
        if (preg_match('/\A(.*?)\s*\(q_(\d+) - Type (\d+)\)\z/', $line, $m) === 1 && $line[0] !== "\t") {
            if ($page === null) {
                throw new RuntimeException("Line $n: a question before the first page.");
            }
            $flush();
            $question = ['qid' => (int) $m[2], 'type' => (int) $m[3], 'text' => trim($m[1]), 'variables' => []];
            continue;
        }
        if (preg_match('/\Av_(\d+)\t([^\t]*)\t([^\t]*)\t(.*)\z/', $line, $m) === 1) {
            if ($question === null) {
                throw new RuntimeException("Line $n: a variable outside a question.");
            }
            if ($variable !== null) {
                $question['variables'][] = $variable;
            }
            $variable = ['id' => (int) $m[1], 'name' => $m[2], 'datatype' => $m[3], 'label' => trim($m[4]), 'options' => []];
            continue;
        }
        if (preg_match('/\A\t\t([^\t]*)(?:\t(.*))?\z/', $line, $m) === 1) {
            if ($variable === null) {
                throw new RuntimeException("Line $n: an option outside a variable.");
            }
            $variable['options'][] = ['code' => trim($m[1]), 'label' => trim($m[2] ?? '')];
            continue;
        }
        throw new RuntimeException("Line $n: not a line of the codebook format: " . mb_substr($line, 0, 80, 'UTF-8'));
    }
    $flush();
    if ($page !== null) {
        $pages[] = $page;
    }
    if ($pages === []) {
        throw new RuntimeException('No page found: this is not a codebook export.');
    }
    return ['title' => $title, 'project' => $project, 'pages' => $pages];
}

/** One line of text as we store it: control characters out, white space single, trimmed. */
function vreg_clean(string $value): string
{
    return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value)));
}

/** True for an option row that is only a placeholder of the source's dropdowns: an empty label or a row of dashes. */
function vreg_is_placeholder(array $option): bool
{
    return $option['label'] === '' || preg_match('/\A-+\z/', $option['label']) === 1;
}

/**
 * Turn the options of one variable into ours: placeholders out, the source code as the key.
 *
 * @return list<array{key: string, label: string}>
 */
function vreg_options(array $variable): array
{
    $options = [];
    $seen = [];
    foreach ($variable['options'] as $option) {
        if (vreg_is_placeholder($option)) {
            continue;
        }
        $key = $option['code'];
        if (preg_match(QuestionOptions::KEY_PATTERN, $key) !== 1) {
            throw new RuntimeException('v_' . $variable['id'] . ': the option code "' . $key . '" cannot be an option key.');
        }
        if (isset($seen[$key])) {
            throw new RuntimeException('v_' . $variable['id'] . ': the option code "' . $key . '" occurs twice.');
        }
        $label = vreg_clean($option['label']);
        if (mb_strlen($label, 'UTF-8') > QuestionOptions::LABEL_MAX) {
            throw new RuntimeException('v_' . $variable['id'] . ': the label of option "' . $key . '" is too long.');
        }
        $seen[$key] = true;
        $options[] = ['key' => $key, 'label' => $label];
    }
    return $options;
}

/**
 * Extend a year list (codes = labels = years, ascending) to $year.
 *
 * @param list<array{key: string, label: string}> $options
 * @return list<array{key: string, label: string}>
 */
function vreg_extend_years(array $options, int $year, string $what): array
{
    if ($options === []) {
        throw new RuntimeException("$what: the year list is empty.");
    }
    $last = 0;
    foreach ($options as $i => $option) {
        if (preg_match('/\A[0-9]{4}\z/', $option['key']) !== 1 || $option['key'] !== $option['label'] || ($i > 0 && (int) $option['key'] !== $last + 1)) {
            throw new RuntimeException("$what: the year list is not a plain run of years (at \"" . $option['key'] . '").');
        }
        $last = (int) $option['key'];
    }
    for ($y = $last + 1; $y <= $year; $y++) {
        $options[] = ['key' => (string) $y, 'label' => (string) $y];
    }
    return $options;
}

/**
 * Decide what to create.
 *
 * @param array $parsed from vreg_parse()
 * @param int $year the current year: the year-of-birth lists run up to it
 * @return array{title: string, pages: list<array{import_key: string, title: string, questions: list<array{import_key: string, type: string, required: bool, dropdown: bool, prompt: string, options: list<array{key: string, label: string}>}>}>, stats: array<string, int>, excluded: list<string>}
 */
function vreg_plan(array $parsed, int $year): array
{
    $pages = [];
    $excluded = [];
    $stats = ['source_variables' => 0, 'excluded_variables' => 0, 'folded_checkbox_variables' => 0, 'multiselect_blocks' => 0, 'mandatory_consents' => 0];
    $years = [];
    foreach ($parsed['pages'] as $sourcePage) {
        $questions = [];
        foreach ($sourcePage['questions'] as $q) {
            $stats['source_variables'] += count($q['variables']);
            $type = $q['type'];
            if (!in_array($type, [VREG_SINGLE_CHOICE, VREG_CHECKBOXES, VREG_DROPDOWN, VREG_TEXT_LINE, VREG_TEXT_BLOB, VREG_COMPOUND, VREG_HIDDEN], true)) {
                throw new RuntimeException('q_' . $q['qid'] . ': unknown question type ' . $type . '.');
            }
            $variables = [];
            foreach ($q['variables'] as $v) {
                if ($type === VREG_HIDDEN || isset(VREG_EXCLUDED_VARIABLES[$v['id']])) {
                    $stats['excluded_variables']++;
                    $excluded[] = 'v_' . $v['id'] . ' ' . $v['label'] . ' (' . (VREG_EXCLUDED_VARIABLES[$v['id']] ?? 'type 911') . ')';
                    continue;
                }
                $variables[] = $v;
            }
            $key = static fn (array $v): string => 'v_' . $v['id'];
            $header = vreg_clean($q['text']);
            if ($type === VREG_CHECKBOXES) {
                if (in_array($q['qid'], VREG_MANDATORY_BLOCKS, true)) {
                    foreach ($variables as $v) { // each consent is its own required question with the one option "Yes"
                        $stats['mandatory_consents']++;
                        $questions[] = ['import_key' => $key($v), 'type' => 'single_choice', 'required' => true, 'dropdown' => false,
                            'prompt' => vreg_clean($v['label']), 'options' => [['key' => '1', 'label' => 'Yes']]];
                    }
                    continue;
                }
                $prompt = $header !== '' ? $header : (VREG_BLOCK_PROMPTS[$q['qid']] ?? '');
                if ($prompt === '') {
                    throw new RuntimeException('q_' . $q['qid'] . ': a checkbox block without a text and without a prompt in VREG_BLOCK_PROMPTS.');
                }
                $boxes = [];
                $after = [];
                foreach ($variables as $v) {
                    if ($v['options'] === []) { // a text variable inside the block ("other, please specify")
                        $after[] = ['import_key' => $key($v), 'type' => 'line', 'required' => false, 'dropdown' => false, 'prompt' => vreg_clean($v['label']), 'options' => []];
                        continue;
                    }
                    $boxes[] = ['key' => $key($v), 'label' => vreg_clean($v['label'])];
                    $stats['folded_checkbox_variables']++;
                }
                if ($boxes !== []) {
                    $stats['multiselect_blocks']++;
                    $questions[] = ['import_key' => 'q_' . $q['qid'], 'type' => 'multiselect', 'required' => false, 'dropdown' => false, 'prompt' => $prompt, 'options' => $boxes];
                }
                array_push($questions, ...$after);
                continue;
            }
            foreach ($variables as $v) {
                if ($type === VREG_TEXT_LINE || $type === VREG_TEXT_BLOB) {
                    $ourType = $type === VREG_TEXT_BLOB ? 'text' : (stripos($v['datatype'], 'E-mail address') !== false ? 'email' : 'line');
                    $questions[] = ['import_key' => $key($v), 'type' => $ourType, 'required' => false, 'dropdown' => false,
                        'prompt' => $header !== '' ? $header : vreg_clean($v['label']), 'options' => [], 'label' => vreg_clean($v['label'])];
                    continue;
                }
                // 111, 131 and every variable of a 361 block: one choice out of the listed options
                $options = vreg_options($v);
                if (isset(VREG_BIRTH_YEAR_VARIABLES[$v['id']])) {
                    $options = vreg_extend_years($options, $year, 'v_' . $v['id']);
                    $years['v_' . $v['id']] = count($options);
                }
                if ($options === []) {
                    throw new RuntimeException('v_' . $v['id'] . ' (' . $v['label'] . '): a choice without options, and not on the list of excluded variables.');
                }
                $label = vreg_clean((string) preg_replace('/\s+\d{4,}\z/', '', $v['label'])); // the number at the end is the source's id of the sub-question
                if ($type === VREG_COMPOUND) {
                    $prompt = $header !== '' ? $header . ' – ' . $label : $label;
                } else {
                    $prompt = $header !== '' ? $header : $label;
                }
                $questions[] = ['import_key' => $key($v), 'type' => 'single_choice', 'required' => in_array($v['id'], VREG_REQUIRED_VARIABLES, true),
                    'dropdown' => count($options) > VREG_DROPDOWN_ABOVE, 'prompt' => $prompt, 'options' => $options,
                    'label' => $label];
            }
        }
        if ($questions === []) {
            continue; // a container page, or a page with only excluded variables
        }
        // two questions of one page with the same text (the postcode questions, one per country): tell them apart by the source's label, and only then by the variable
        $count = array_count_values(array_column($questions, 'prompt'));
        foreach ($questions as $i => $question) {
            if ($count[$question['prompt']] > 1 && isset($question['label']) && $question['label'] !== '' && !str_contains($question['prompt'], $question['label'])) {
                $questions[$i]['prompt'] .= ' – ' . $question['label']; // as for a 361 block: the source's own label, e.g. "PLZ - Austria"
            }
        }
        $count = array_count_values(array_column($questions, 'prompt'));
        foreach ($questions as $i => $question) {
            if ($count[$question['prompt']] > 1) {
                $questions[$i]['prompt'] .= ' [' . $question['import_key'] . ']';
            }
            unset($questions[$i]['label']);
        }
        foreach ($questions as $question) {
            if (mb_strlen($question['prompt'], 'UTF-8') > Questions::PROMPT_MAX || $question['prompt'] === '') {
                throw new RuntimeException($question['import_key'] . ': the prompt is empty or too long.');
            }
        }
        $pageTitle = vreg_clean($sourcePage['title']);
        if ($pageTitle === '' || mb_strlen($pageTitle, 'UTF-8') > SurveyPages::TITLE_MAX) {
            throw new RuntimeException('Page ' . $sourcePage['number'] . ': the title is empty or too long.');
        }
        $pages[] = ['import_key' => 'pg' . $sourcePage['pgid'], 'title' => $pageTitle, 'questions' => array_values($questions)];
    }
    $keys = [];
    foreach ($pages as $page) {
        foreach ($page['questions'] as $question) {
            if (isset($keys[$question['import_key']]) || preg_match(Questions::IMPORT_KEY_PATTERN, $question['import_key']) !== 1) {
                throw new RuntimeException('Import key used twice or not valid: ' . $question['import_key']);
            }
            $keys[$question['import_key']] = true;
        }
    }
    $title = vreg_clean($parsed['title']);
    if ($title === '' || mb_strlen($title, 'UTF-8') > Surveys::TITLE_MAX) {
        throw new RuntimeException('The title of the survey is empty or too long.');
    }
    $stats['year_lists'] = count($years);
    return ['title' => $title, 'pages' => $pages, 'stats' => $stats, 'excluded' => $excluded];
}

/**
 * The numbers of a plan, for the report and for the checks against the source.
 *
 * @return array<string, int>
 */
function vreg_counts(array $plan): array
{
    $c = ['pages' => count($plan['pages']), 'questions' => 0, 'options' => 0, 'dropdowns' => 0, 'required' => 0, 'multiselect_options' => 0,
        'type_text' => 0, 'type_email' => 0, 'type_line' => 0, 'type_integer' => 0, 'type_single_choice' => 0, 'type_multiselect' => 0];
    foreach ($plan['pages'] as $page) {
        foreach ($page['questions'] as $q) {
            $c['questions']++;
            $c['options'] += count($q['options']);
            $c['dropdowns'] += $q['dropdown'] ? 1 : 0;
            $c['required'] += $q['required'] ? 1 : 0;
            $c['type_' . $q['type']]++;
            if ($q['type'] === 'multiselect') {
                $c['multiselect_options'] += count($q['options']);
            }
        }
    }
    return $c;
}

/**
 * Create the draft survey of a plan in one transaction (all or nothing). The survey is a draft, in English, not
 * public, and has no rules.
 *
 * @return array{id: int, slug: string}
 */
function vreg_create(array $plan, string $mode, int $userId): array
{
    db()->beginTransaction();
    try {
        $id = Surveys::create('en', $plan['title'], $mode, false, $userId);
        foreach ($plan['pages'] as $i => $page) {
            if ($i === 0) {
                $pageId = SurveyPages::firstId($id); // Surveys::create() made the first page
                SurveyPages::setImportKey($pageId, $page['import_key']);
            } else {
                $pageId = SurveyPages::create($id, $i + 1, $page['import_key']);
            }
            SurveyPages::saveTranslation($pageId, 'en', $page['title'], null);
            foreach ($page['questions'] as $position => $q) {
                $qid = Questions::create($id, $position + 1, $q['required'], $q['type'], $pageId, $q['dropdown'], $q['import_key']);
                Questions::savePrompt($qid, 'en', $q['prompt']);
                foreach ($q['options'] as $o => $option) {
                    $optionId = QuestionOptions::add($qid, $option['key'], $o + 1);
                    if ($optionId === null) {
                        throw new RuntimeException($q['import_key'] . ': option "' . $option['key'] . '" was refused.');
                    }
                    QuestionOptions::saveLabel($optionId, 'en', $option['label']);
                }
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    $survey = Surveys::find($id);
    return ['id' => $id, 'slug' => (string) $survey['slug']];
}
