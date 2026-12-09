<?php
$configPath = __DIR__ . '/db.config.php';

if (!is_readable($configPath)) {
    die(
        'Database connection failed: db.config.php is missing. '
        . 'Copy db.config.example.php to db.config.php and set your password.'
    );
}

$dbConfig = require $configPath;
$dbHost = (string) ($dbConfig['host'] ?? '127.0.0.1');
$dbPort = (string) ($dbConfig['port'] ?? '3306');
$dbName = (string) ($dbConfig['dbname'] ?? 'myappdb');
$dbUser = (string) ($dbConfig['user'] ?? 'dbeaver_user');
$dbPassword = $dbConfig['password'] ?? '';

$placeholderPasswords = ['PUT_MY_PASSWORD_HERE', 'YourNewStrongPasswordHere', 'MY_REAL_PASSWORD'];
if ($dbPassword === '' || in_array($dbPassword, $placeholderPasswords, true)) {
    die(
        'Database connection failed: MySQL password not configured. '
        . 'Open db.config.php and set password to the exact same value as in DBeaver (Connection settings → Password).'
    );
}

// Connect via local SSH tunnel (see db.config.php host/port). Do not use 138.197.27.95 here.
$storiesDbDsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4;connect_timeout=5',
    $dbHost,
    $dbPort,
    $dbName
);

/** @var PDO|null */
$pdo = null;

function stories_connect(): PDO
{
    global $pdo, $storiesDbDsn, $dbUser, $dbPassword, $dbHost, $dbPort;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    try {
        $pdo = new PDO(
            $storiesDbDsn,
            $dbUser,
            $dbPassword,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (str_contains($msg, '2002') || str_contains($msg, 'Connection refused')) {
            die(
                'Database connection failed: Nothing is listening on '
                . $dbHost . ':' . $dbPort . ' (Connection refused). '
                . 'The SSH tunnel is not running. '
                . 'One-time fix: open Terminal, cd to your stories folder, and run '
                . '<code>./install-db-tunnel-autostart.sh</code> — the tunnel will start automatically on login. '
                . 'Or run <code>./start-db-tunnel.sh</code> manually and keep that window open.'
            );
        }
        die('Database connection failed: ' . $msg);
    }

    ensure_story_topic_schema($pdo);

    return $pdo;
}

function ensure_story_topic_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $readyFlag = __DIR__ . '/data/.story-topic-schema-ready';
    $needsSeed = !is_file($readyFlag);

    $stmt = $pdo->query("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'books'
          AND COLUMN_NAME = 'story_topic'
    ");
    if (!$stmt->fetchColumn()) {
        $pdo->exec('ALTER TABLE books ADD COLUMN story_topic VARCHAR(255) NULL');
        $needsSeed = true;
    }

    if ($needsSeed) {
        seed_story_topics($pdo);
        if (!is_dir(dirname($readyFlag))) {
            mkdir(dirname($readyFlag), 0775, true);
        }
        file_put_contents($readyFlag, date('c') . "\n");
    }

    $checked = true;
}

function seed_story_topics(PDO $pdo): void
{
    require_once __DIR__ . '/story-topics-data.php';
    $topicsByTitle = story_topics_by_title();
    if ($topicsByTitle === []) {
        return;
    }

    $stmt = $pdo->prepare('UPDATE books SET story_topic = :story_topic WHERE title = :title');
    foreach ($topicsByTitle as $title => $topic) {
        $stmt->execute([
            'story_topic' => $topic,
            'title' => $title,
        ]);
    }

    if (is_file(__DIR__ . '/cache-lib.php')) {
        require_once __DIR__ . '/cache-lib.php';
        home_page_cache_clear();
    }
}

if (!defined('STORIES_SKIP_DB') || !STORIES_SKIP_DB) {
    stories_connect();
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Root-absolute extensionless site URL.
 * e.g. app_url('explore.php') => '/explore', app_url('book.php?id=3') => '/book?id=3'
 * Under a subdirectory install: '/stories/book?id=3'
 */
function app_url(string $path): string
{
    $path = ltrim($path, '/');
    if ($path === '' || $path === 'index.php' || $path === 'index') {
        $relative = 'index';
    } else {
        $file = $path;
        $suffix = '';
        if (preg_match('~^([^?#]+)(.*)$~', $path, $matches)) {
            $file = $matches[1];
            $suffix = $matches[2];
        }

        if (str_ends_with(strtolower($file), '.php')) {
            $file = substr($file, 0, -4);
        }

        $relative = ($file === 'index' ? 'index' : $file) . $suffix;
    }

    return app_path_prefix() . '/' . ltrim($relative, '/');
}

/** Absolute URL path for JSON/audio API endpoints (works from any page URL). */
function app_api_url(string $path): string
{
    return app_url($path);
}

/** Site path prefix: '' at domain root, or '/stories' under a subdirectory. */
function app_path_prefix(): string
{
    return app_base_path();
}

function default_cover(?string $title = null): string
{
    $text = $title !== null && $title !== '' ? $title : 'Science Story';
    return 'https://placehold.co/400x560/5b6ee1/ffffff?text=' . rawurlencode($text);
}

function app_base_path(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }

    // Prefer the app directory from this file's location vs document root,
    // so nested pretty URLs like /class/MsKim still resolve assets at site root.
    $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $appRoot = realpath(__DIR__) ?: '';
    if ($docRoot !== '' && $appRoot !== '' && str_starts_with($appRoot, $docRoot)) {
        $prefix = substr($appRoot, strlen($docRoot));
        $base = ($prefix === false || $prefix === '' || $prefix === '/')
            ? ''
            : rtrim(str_replace('\\', '/', $prefix), '/');
        return $base;
    }

    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    // Ignore pretty-URL folders like /class/... — use the real PHP script directory.
    if (preg_match('#/class(?:/|$)#', $scriptName)) {
        $scriptName = preg_replace('#/class(?:/.*)?$#', '/class.php', $scriptName) ?? $scriptName;
    }
    $scriptDir = dirname($scriptName);
    $base = ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.') ? '' : rtrim($scriptDir, '/');
    return $base;
}

/** Cache-busted root-absolute URL for static assets (CSS, JS). */
function asset_url(string $file): string
{
    $relative = ltrim($file, '/');
    $diskPath = __DIR__ . '/' . $relative;
    $prefix = app_path_prefix();
    $urlPath = ($prefix === '' ? '' : $prefix) . '/' . $relative;
    if (!is_file($diskPath)) {
        return $urlPath;
    }

    return $urlPath . '?v=' . filemtime($diskPath);
}

function render_stylesheet(): void
{
    require __DIR__ . '/header.php';
    echo '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n";
    echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n";
    echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap" media="print" onload="this.media=\'all\'">' . "\n";
    echo '<noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fredoka:wght@400;500;600;700&family=Outfit:wght@400;500;600;700;800&display=swap"></noscript>' . "\n";
    echo '<link rel="stylesheet" href="' . e(asset_url('styles.css')) . '">' . "\n";
}

/**
 * Resolve cover image for <img src>. Fixes paths under /stories/ and falls back if file is missing.
 */
function cover_image_src(?string $url, ?string $title = null): string
{
    if ($url === null || trim($url) === '') {
        return default_cover($title);
    }

    $url = trim($url);
    $base = app_base_path();
    $pathOnly = $url;

    if (preg_match('#^https?://#i', $url)) {
        $parsed = parse_url($url);
        $pathOnly = $parsed['path'] ?? $url;
    }

    // Normalize to a browser path under the app (e.g. /stories/uploads/covers/file.png)
    if (preg_match('#/uploads/covers/([a-zA-Z0-9._-]+\.png)$#i', $pathOnly, $m)) {
        $browserPath = $base . '/uploads/covers/' . $m[1];
        $diskPath = books_covers_dir() . '/' . $m[1];
    } elseif (preg_match('#^uploads/covers/([a-zA-Z0-9._-]+\.png)$#i', $pathOnly, $m)) {
        $browserPath = $base . '/uploads/covers/' . $m[1];
        $diskPath = books_covers_dir() . '/' . $m[1];
    } elseif (str_starts_with($pathOnly, '/images/') || str_starts_with($pathOnly, '/uploads/')) {
        $browserPath = $base . $pathOnly;
        $diskPath = __DIR__ . '/' . ltrim(str_replace($base, '', $browserPath), '/');
    } elseif (str_starts_with($pathOnly, '/')) {
        $browserPath = str_starts_with($pathOnly, $base . '/') ? $pathOnly : $base . $pathOnly;
        $diskPath = __DIR__ . '/' . ltrim(str_replace($base, '', $browserPath), '/');
    } else {
        $browserPath = $base . '/' . ltrim($pathOnly, '/');
        $diskPath = __DIR__ . '/' . ltrim($pathOnly, '/');
    }

    if (isset($diskPath) && is_file($diskPath)) {
        return $browserPath;
    }

    return default_cover($title);
}

function books_covers_dir(): string
{
    return __DIR__ . '/uploads/covers';
}

function cover_slug_from_title(string $title): string
{
    $title = strtolower(trim($title));
    $title = str_replace(["'", '"', '’', '—', '–'], '', $title);
    $title = preg_replace('/[^a-z0-9]+/', '_', $title) ?? $title;

    return trim($title, '_');
}

function cover_storage_url(string $filename): string
{
    return 'uploads/covers/' . ltrim($filename, '/');
}

function cover_filename_from_url(?string $url): ?string
{
    if ($url === null || trim($url) === '') {
        return null;
    }

    if (preg_match('#/uploads/covers/([a-zA-Z0-9._-]+\.(?:png|jpe?g|webp|gif))$#i', trim($url), $m)) {
        return $m[1];
    }

    return null;
}

function find_cover_file_for_title(string $title): ?string
{
    $dir = books_covers_dir();
    $slug = cover_slug_from_title($title);
    $candidates = [
        'cover_the_' . $slug . '.png',
        'cover_' . $slug . '.png',
    ];

    foreach ($candidates as $file) {
        if (is_file($dir . '/' . $file)) {
            return $file;
        }
    }

    return null;
}

/** @return array{updated: int, missing: list<string>} */
function sync_book_cover_urls(PDO $pdo, bool $approvedOnly = true): array
{
    $sql = 'SELECT book_id, title, cover_image_url FROM books';
    if ($approvedOnly) {
        $sql .= " WHERE status = 'approved'";
    }
    $sql .= ' ORDER BY book_id';

    $stmt = $pdo->query($sql);
    $update = $pdo->prepare('UPDATE books SET cover_image_url = ? WHERE book_id = ?');
    $updated = 0;
    $missing = [];

    foreach ($stmt->fetchAll() as $row) {
        $bookId = (int) ($row['book_id'] ?? 0);
        $title = trim((string) ($row['title'] ?? ''));
        $current = trim((string) ($row['cover_image_url'] ?? ''));

        $filename = cover_filename_from_url($current);
        if ($filename !== null && is_file(books_covers_dir() . '/' . $filename)) {
            $storageUrl = cover_storage_url($filename);
        } else {
            $filename = find_cover_file_for_title($title);
            if ($filename === null) {
                $missing[] = '#' . $bookId . ' — ' . $title;
                continue;
            }
            $storageUrl = cover_storage_url($filename);
        }

        if ($current !== $storageUrl) {
            $update->execute([$storageUrl, $bookId]);
            $updated += 1;
        }
    }

    return ['updated' => $updated, 'missing' => $missing];
}

/** Science box columns filling left and right edges (center stays clear). */
function render_page_header(string $title, ?string $lead = null): void
{
    echo '<header class="page-header">';
    echo '<h1 class="page-title">' . e($title) . '</h1>';
    if ($lead !== null && $lead !== '') {
        echo '<p class="page-lead">' . e($lead) . '</p>';
    }
    echo '</header>';
}

function render_fun_background(bool $minimal = false): void
{
    // Body gradient only — no decorative overlay layers.
}

function topic_class(string $name): string
{
    $map = [
        'Space' => 'topic-space',
        'Space & Earth Science' => 'topic-space-earth',
        'Body' => 'topic-body',
        'Human Body' => 'topic-body',
        'Plants' => 'topic-plants',
        'Plants & Animals' => 'topic-plants',
        'Animals' => 'topic-animals',
        'Weather' => 'topic-weather',
        'Microbes' => 'topic-germs',
        'Germs' => 'topic-germs',
        'Earth Science' => 'topic-earth-science',
        'Weather and Atmosphere' => 'topic-earth-science',
        'Ocean' => 'topic-earth-science',
        'Engineering' => 'topic-engineering',
        'Physical Science' => 'topic-physical-science',
        'Chemistry' => 'topic-chemistry',
    ];
    return $map[$name] ?? 'topic-default';
}

/** Combined browse group that contains Space + Earth Science. */
function space_earth_topic_group_slug(): string
{
    return 'Space & Earth Science';
}

/** @return list<string> */
function space_earth_topic_members(): array
{
    return ['Space', 'Earth Science'];
}

function is_space_earth_topic(string $topic): bool
{
    $topic = trim($topic);
    return $topic === space_earth_topic_group_slug()
        || in_array($topic, space_earth_topic_members(), true);
}

/**
 * Category names used for SQL filtering.
 * Combined Space & Earth Science expands to both member categories.
 *
 * @return list<string>
 */
function topic_filter_category_names(string $topic): array
{
    $topic = trim($topic);
    if ($topic === '') {
        return [];
    }
    if ($topic === space_earth_topic_group_slug()) {
        return space_earth_topic_members();
    }

    return [$topic];
}

function physical_science_topic_slug(): string
{
    return 'Physical Science';
}

function is_physical_science_topic(string $topic): bool
{
    return trim($topic) === physical_science_topic_slug();
}

/** @return list<string> */
function physical_science_level_options(): array
{
    return ['Basic', 'Intermediate'];
}

function normalize_story_level_filter(string $level): string
{
    $level = trim($level);
    return in_array($level, physical_science_level_options(), true) ? $level : '';
}

function primary_category(?string $categories): string
{
    if ($categories === null || $categories === '') {
        return '';
    }
    $parts = array_map('trim', explode(',', $categories));
    return $parts[0] ?? '';
}

function estimate_reading_minutes(string $text): int
{
    $words = str_word_count(strip_tags($text));
    return max(5, (int) ceil(max(1, $words) / 200));
}

/** At most N words per line; wraps the full text with line breaks. */
function format_text_word_break_html(string $text, int $wordsPerLine): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }

    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($words === false || $words === []) {
        return e($text);
    }

    $wordsPerLine = max(1, $wordsPerLine);
    if (count($words) <= $wordsPerLine) {
        return e($text);
    }

    $lines = [];
    foreach (array_chunk($words, $wordsPerLine) as $chunk) {
        $lines[] = e(implode(' ', $chunk));
    }

    return implode('<br>', $lines);
}

function format_story_title_html(string $title, int $wordsPerLine = 3): string
{
    return format_text_word_break_html($title, $wordsPerLine);
}

function format_story_description_html(string $description, int $wordsPerLine = 6): string
{
    return format_text_word_break_html($description, $wordsPerLine);
}

/**
 * Curated difficulty level for stories ('Basic', 'Intermediate', 'Advanced', or null).
 * Supports per-book overrides and per-category defaults.
 */
function story_level_for_book(?string $categories, int $bookId = 0): ?string
{
    $bookLevels = [
        // Physical Science — Basic (The Matter Mystery through Speed and Velocity)
        66 => 'Basic', // The Matter Mystery
        67 => 'Basic', // The Day Water Changed Its Mind
        68 => 'Basic', // The Water That Wouldn't Stay Still
        69 => 'Basic', // The Mystery of the Heavy Little Cube
        70 => 'Basic', // The Ship That Wouldn't Sink
        71 => 'Basic', // The Mystery of Heat and Temperature
        72 => 'Basic', // The Heat That Traveled Three Ways
        73 => 'Basic', // The Backpack That Felt Lighter
        74 => 'Basic', // The Energy That Made Everything Happen
        96 => 'Basic', // The Race Around the Park: Speed and Velocity
        // Physical Science — Intermediate (Force through Friction in Action)
        105 => 'Intermediate', // The Push-and-Pull Adventure
        107 => 'Intermediate', // The Tug-of-War Mystery
        108 => 'Intermediate', // The Secret of the Snowy Mountain
        109 => 'Intermediate', // The Mystery of Sharp Edges and Wide Tracks
        110 => 'Intermediate', // The Amazing World of Water Pressure
        111 => 'Intermediate', // The Invisible Push of Air
        112 => 'Intermediate', // Friction in Action
        // Animals — explicit Basic entries for newly added stories
        113 => 'Basic', // A Home for Every Living Thing
        114 => 'Basic', // How Do Living Things Adapt?
    ];
    if ($bookId > 0 && isset($bookLevels[$bookId])) {
        return $bookLevels[$bookId];
    }

    $categoryLevels = [
        'Space' => 'Basic',
        'Plants' => 'Basic',
        'Animals' => 'Basic',
        'Earth Science' => 'Basic',
        'Human Body' => 'Basic',
        'Microbes' => 'Basic',
        'Chemistry' => 'Intermediate',
    ];

    if ($categories !== null && $categories !== '') {
        foreach (array_map('trim', explode(',', $categories)) as $cat) {
            if ($cat !== '' && isset($categoryLevels[$cat])) {
                return $categoryLevels[$cat];
            }
        }
    }

    return null;
}

function story_level_label(string $level): string
{
    $key = 'story.level_' . strtolower(trim($level));
    if (function_exists('t')) {
        $translated = t($key);
        if ($translated !== $key) {
            return $translated;
        }
    }

    return 'Level: ' . $level;
}

function render_topic_tags(?string $categories, ?string $storyTopic = null, ?int $bookId = null): void
{
    render_story_card_bubbles($categories, $storyTopic, false, $bookId);
}

function render_story_card_bubbles(?string $categories, ?string $storyTopic = null, bool $homeStyle = false, ?int $bookId = null): void
{
    $storyTopic = trim((string) ($storyTopic ?? ''));
    $categoryParts = [];
    if ($categories !== null && $categories !== '') {
        foreach (array_map('trim', explode(',', $categories)) as $cat) {
            if ($cat !== '') {
                $categoryParts[] = $cat;
            }
        }
    }

    $bookId = $bookId !== null ? (int) $bookId : 0;
    $storyLevel = story_level_for_book($categories, $bookId);
    if ($bookId > 0 && !function_exists('is_quiz_completed_for_viewer') && is_file(__DIR__ . '/quiz-progress-lib.php')) {
        require_once __DIR__ . '/quiz-progress-lib.php';
    }
    $inClassroom = function_exists('classroom_current_id') && classroom_current_id() > 0;
    $quizDone = !$inClassroom
        && $bookId > 0
        && function_exists('is_quiz_completed_for_viewer')
        && is_quiz_completed_for_viewer($bookId);

    if ($categoryParts === [] && $storyTopic === '' && $storyLevel === null && !$quizDone) {
        return;
    }

    $wrapperClass = $homeStyle ? 'story-card-bubbles story-card-bubbles-home' : 'topic-tags';
    $wrapperAttrs = $bookId > 0 ? ' data-book-id="' . $bookId . '"' : '';
    echo '<div class="' . $wrapperClass . '"' . $wrapperAttrs . '>';

    $catsToShow = $homeStyle ? [primary_category($categories)] : $categoryParts;
    foreach ($catsToShow as $cat) {
        if ($cat === '') {
            continue;
        }
        $tagClass = 'topic-tag category-btn ' . topic_class($cat);
        if ($homeStyle) {
            $tagClass = 'home-story-tag ' . $tagClass;
        }
        $label = function_exists('topic_label') ? topic_label($cat) : $cat;
        if ($homeStyle && (!function_exists('is_spanish') || !is_spanish())) {
            $label = strtoupper($label);
        } elseif ($homeStyle && function_exists('is_spanish') && is_spanish()) {
            $label = mb_strtoupper($label, 'UTF-8');
        }
        echo '<span class="' . $tagClass . '">' . e($label) . '</span>';
    }

    if ($storyTopic !== '') {
        $tagClass = 'topic-tag story-topic-tag';
        if ($homeStyle) {
            $tagClass = 'home-story-tag ' . $tagClass;
        }
        $topicLabel = function_exists('story_topic_label') ? story_topic_label($storyTopic) : $storyTopic;
        echo '<span class="' . $tagClass . '">' . e($topicLabel) . '</span>';
    }

    if ($storyLevel !== null) {
        $levelSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $storyLevel) ?? 'basic');
        $tagClass = 'topic-tag story-level-tag story-level-' . trim($levelSlug, '-');
        if ($homeStyle) {
            $tagClass = 'home-story-tag ' . $tagClass;
        }
        echo '<span class="' . $tagClass . '">' . e(story_level_label($storyLevel)) . '</span>';
    }

    if ($quizDone) {
        $tagClass = 'topic-tag quiz-done-tag';
        if ($homeStyle) {
            $tagClass = 'home-story-tag ' . $tagClass;
        }
        echo '<span class="' . $tagClass . '" title="' . e(function_exists('t') ? t('book.quiz_done_title') : 'Quiz completed') . '">'
            . e(function_exists('t') ? t('book.quiz_done') : 'Quiz done ✓')
            . '</span>';
    }

    echo '</div>';
}

/** @return list<array{label: string, slug: string, icon: string, class: string}> */
function home_topic_tiles(): array
{
    return [
        ['label' => 'Space & Earth Science', 'slug' => 'Space & Earth Science', 'icon' => '🌍', 'class' => 'topic-space-earth'],
        ['label' => 'Plants', 'slug' => 'Plants', 'icon' => '🌱', 'class' => 'topic-plants'],
        ['label' => 'Animals', 'slug' => 'Animals', 'icon' => '🐾', 'class' => 'topic-animals'],
        ['label' => 'Human Body', 'slug' => 'Human Body', 'icon' => '🫀', 'class' => 'topic-body'],
        ['label' => 'Microbes', 'slug' => 'Microbes', 'icon' => '🦠', 'class' => 'topic-germs'],
        ['label' => 'Physical Science', 'slug' => 'Physical Science', 'icon' => '⚛️', 'class' => 'topic-physical-science'],
        ['label' => 'Chemistry', 'slug' => 'Chemistry', 'icon' => '🧪', 'class' => 'topic-chemistry'],
    ];
}

/** Curated stories shown in the home page "Latest Stories" section. */
function home_featured_story_ids(): array
{
    return [39, 54, 70, 5, 43, 41];
}

/** Curated editor picks shown between Latest Stories rows on the homepage. */
function home_top_pick_story_ids(): array
{
    return [75, 44, 71];
}

/**
 * Curated display order for stories within a topic category.
 * Listed IDs appear first in this exact order; any additional stories in the
 * category appear afterward ordered by created_at ASC, book_id ASC.
 *
 * @return list<int>
 */
function topic_story_order_ids(string $topic): array
{
    $orders = [
        'Plants' => [
            40, // The Seed That Slept Underground
            46, // The Plant With Many Jobs
            45, // The Tree That Made Its Own Lunch
            54, // The Stem That Carried a River
            52, // The Flower That Sent a Message
            55, // The Forest That Stayed Green
            56, // The Trees That Let Go
            57, // The Plants That Saved Every Drop
            58, // The Plants That Ate Lunch
            89, // The Forest Mystery
            92, // The Forest Team
            53, // The Web in the Meadow
        ],
        'Animals' => [
            75, // The Mystery of the Sunny Stone
            76, // The Mystery of Day and Night Animals
            77, // The Backbone Clue
            78, // The Pond Puzzle
            79, // The Butterfly Garden Clue
            81, // The Feather Trail
            84, // The Scaly Trail
            83, // The Six Leg Secret
            80, // The Cozy Cave Clue
            82, // The Hidden Color Clue
            113, // A Home for Every Living Thing
            114, // How Do Living Things Adapt?
        ],
        'Space' => [
            6,  // The Town That Forgot the Stars
            41, // The Planetary Adventure
            85, // The Day the Sun Disappeared
        ],
        'Earth Science' => [
            50, // The Earth with Hidden Layers
            49, // The Raindrop That Took a Trip
            44, // The Cloud That Came Down
            51, // The Mountain That Rumbled
            88, // The Wind That Came and Went
            87, // The Air that Loved to Climb
            43, // The Sky That Started Spinning
            95, // The Treasure That Never Runs Out
            47, // The Creatures of the Midnight Sea
            93, // The River That Couldn't Smile
            86, // The Dancing Lights in the Sky
        ],
        'Space & Earth Science' => [
            6,  // The Town That Forgot the Stars
            41, // The Planetary Adventure
            85, // The Day the Sun Disappeared
            50, // The Earth with Hidden Layers
            49, // The Raindrop That Took a Trip
            44, // The Cloud That Came Down
            51, // The Mountain That Rumbled
            88, // The Wind That Came and Went
            87, // The Air that Loved to Climb
            43, // The Sky That Started Spinning
            95, // The Treasure That Never Runs Out
            47, // The Creatures of the Midnight Sea
            93, // The River That Couldn't Smile
            86, // The Dancing Lights in the Sky
        ],
        'Human Body' => [
            59, // The Body's Hidden Frame
            60, // The Breath That Took a Journey
            63, // The Food Tunnel Adventure
            62, // The River Inside You
            5,  // The Message in the Blood Drop
            48, // The Control Room Inside Your Head
            64, // The Body's Tiny Defense System
            61, // The Message Highway Inside You
        ],
    ];

    return $orders[$topic] ?? [];
}

/** @return list<array<string, mixed>> */
function home_fetch_books_by_ids(PDO $pdo, array $bookIds): array
{
    $bookIds = array_values(array_filter(array_map('intval', $bookIds)));
    if ($bookIds === []) {
        return [];
    }

    $idList = implode(',', $bookIds);
    if (function_exists('ensure_book_i18n_schema')) {
        ensure_book_i18n_schema($pdo);
    }

    $stmt = $pdo->prepare("
        SELECT
            b.book_id,
            b.title,
            b.author_name,
            b.description,
            b.cover_image_url,
            b.age_group,
            b.price_cents,
            b.book_format,
            b.story_topic,
            b.title_es,
            b.description_es,
            b.pdf_file_path_es,
            GROUP_CONCAT(DISTINCT c.category_name ORDER BY c.category_name SEPARATOR ', ') AS categories
        FROM books b
        LEFT JOIN book_categories bc ON b.book_id = bc.book_id
        LEFT JOIN categories c ON bc.category_id = c.category_id
        WHERE b.status = 'approved'
          AND b.book_id IN ({$idList})
        GROUP BY b.book_id
        ORDER BY FIELD(b.book_id, {$idList})
    ");
    $stmt->execute();

    return $stmt->fetchAll();
}


function status_class(string $status): string
{
    $allowed = ['approved', 'under_review', 'rejected', 'draft', 'needs_edits'];
    return in_array($status, $allowed, true) ? 'status-' . $status : 'status-draft';
}

function ensure_book_pdf_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $readyFlag = __DIR__ . '/data/.pdf-schema-ready';
    if (is_file($readyFlag)) {
        $checked = true;
        return;
    }

    $stmt = $pdo->query("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'books'
          AND COLUMN_NAME IN ('pdf_file_path', 'book_format')
    ");
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array('pdf_file_path', $existing, true)) {
        $pdo->exec('ALTER TABLE books ADD COLUMN pdf_file_path TEXT NULL');
    }
    if (!in_array('book_format', $existing, true)) {
        $pdo->exec("ALTER TABLE books ADD COLUMN book_format VARCHAR(20) NOT NULL DEFAULT 'pages'");
    }

    if (!is_dir(dirname($readyFlag))) {
        mkdir(dirname($readyFlag), 0775, true);
    }
    file_put_contents($readyFlag, date('c') . "\n");

    $checked = true;
}

function books_upload_dir(): string
{
    return __DIR__ . '/uploads/books';
}

function is_safe_pdf_path(?string $path): bool
{
    if ($path === null || $path === '') {
        return false;
    }
    if (str_contains($path, '..') || str_starts_with($path, '/')) {
        return false;
    }
    return (bool) preg_match('#^uploads/books/[a-zA-Z0-9._-]+\.pdf$#', $path);
}

/** @return list<string> */
function admin_story_statuses(): array
{
    return ['draft', 'under_review', 'approved', 'rejected', 'needs_edits'];
}

/** @return list<string> */
function admin_science_topics(): array
{
    return ['Space', 'Human Body', 'Plants', 'Animals', 'Weather', 'Microbes', 'Earth Science', 'Engineering', 'Physical Science', 'Chemistry'];
}

function delete_book_files(array $book): void
{
    $pdfPath = $book['pdf_file_path'] ?? '';
    if (is_string($pdfPath) && is_safe_pdf_path($pdfPath)) {
        $disk = __DIR__ . '/' . $pdfPath;
        if (is_file($disk)) {
            @unlink($disk);
        }
    }

    $coverUrl = $book['cover_image_url'] ?? '';
    if (is_string($coverUrl) && preg_match('#/uploads/covers/([a-zA-Z0-9._-]+\.png)$#i', $coverUrl, $m)) {
        $disk = books_covers_dir() . '/' . $m[1];
        if (is_file($disk)) {
            @unlink($disk);
        }
    }
}

function delete_book_sidecar_data(int $bookId): void
{
    if ($bookId <= 0) {
        return;
    }

    $paths = [
        __DIR__ . '/data/quiz/' . $bookId . '.json',
        __DIR__ . '/data/read-aloud/' . $bookId . '.json',
    ];
    foreach ($paths as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    $audioDir = __DIR__ . '/data/read-aloud/audio/' . $bookId;
    if (is_dir($audioDir)) {
        foreach (glob($audioDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($audioDir);
    }
}

function book_has_order_history(PDO $pdo, int $bookId): bool
{
    if ($bookId <= 0) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('SELECT 1 FROM order_items WHERE book_id = ? LIMIT 1');
        $stmt->execute([$bookId]);
        return (bool) $stmt->fetchColumn();
    } catch (PDOException $ex) {
        return false;
    }
}

function delete_book_by_id(PDO $pdo, int $bookId): bool
{
    if ($bookId <= 0) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT book_id, pdf_file_path, cover_image_url
            FROM books
            WHERE book_id = ?
            LIMIT 1
        ');
        $stmt->execute([$bookId]);
        $book = $stmt->fetch();
        if (!$book) {
            return false;
        }

        if (book_has_order_history($pdo, $bookId)) {
            error_log('delete_book_by_id blocked for book ' . $bookId . ': purchase history exists.');
            return false;
        }

        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM reports WHERE book_id = ?')->execute([$bookId]);
        $pdo->prepare('DELETE FROM book_pages WHERE book_id = ?')->execute([$bookId]);
        $pdo->prepare('DELETE FROM book_categories WHERE book_id = ?')->execute([$bookId]);
        $pdo->prepare('DELETE FROM submissions WHERE book_id = ?')->execute([$bookId]);

        if (is_file(__DIR__ . '/reviews-lib.php')) {
            require_once __DIR__ . '/reviews-lib.php';
            ensure_book_reviews_schema($pdo);
            $pdo->prepare('DELETE FROM book_reviews WHERE book_id = ?')->execute([$bookId]);
        }

        if (is_file(__DIR__ . '/favorites-lib.php')) {
            require_once __DIR__ . '/favorites-lib.php';
            ensure_user_favorites_schema($pdo);
            $pdo->prepare('DELETE FROM user_favorites WHERE book_id = ?')->execute([$bookId]);
        }
        if (is_file(__DIR__ . '/quiz-progress-lib.php')) {
            require_once __DIR__ . '/quiz-progress-lib.php';
            ensure_user_quiz_completions_schema($pdo);
            $pdo->prepare('DELETE FROM user_quiz_completions WHERE book_id = ?')->execute([$bookId]);
        }

        if (is_file(__DIR__ . '/stripe-lib.php')) {
            require_once __DIR__ . '/stripe-lib.php';
            ensure_purchase_schema($pdo);
            $pdo->prepare('DELETE FROM user_library WHERE book_id = ?')->execute([$bookId]);
        }

        $pdo->prepare('DELETE FROM books WHERE book_id = ?')->execute([$bookId]);
        $pdo->commit();

        delete_book_files($book);
        delete_book_sidecar_data($bookId);

        return true;
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($ex->getMessage());
        return false;
    }
}

/** @return list<int> */
function purge_unapproved_books(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT book_id, title, status
        FROM books
        WHERE status != 'approved'
        ORDER BY book_id
    ");
    $removed = [];

    foreach ($stmt->fetchAll() as $row) {
        $bookId = (int) ($row['book_id'] ?? 0);
        if ($bookId <= 0) {
            continue;
        }
        if (delete_book_by_id($pdo, $bookId)) {
            $removed[] = $bookId;
        }
    }

    return $removed;
}
