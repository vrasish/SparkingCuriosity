<?php
require_once __DIR__ . '/cache-lib.php';

$topicFilter = trim((string) ($_GET['topic'] ?? ''));
$topicAliases = [
    'Ocean' => 'Earth Science',
    'Weather and Atmosphere' => 'Earth Science',
    'Plants & Animals' => 'Plants',
    'Germs' => 'Microbes',
    'Body' => 'Human Body',
    'Space and Earth Science' => 'Space & Earth Science',
];
if (isset($topicAliases[$topicFilter])) {
    $topicFilter = $topicAliases[$topicFilter];
}
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$rawLevelFilter = trim((string) ($_GET['level'] ?? ''));

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/favorites-lib.php';
require_once __DIR__ . '/classroom-lib.php';

$topicCategoryNames = topic_filter_category_names($topicFilter);
$isSpaceEarthGroup = is_space_earth_topic($topicFilter);
$spaceEarthGroupSlug = space_earth_topic_group_slug();
$spaceEarthMembers = space_earth_topic_members();
$isPhysicalScienceTopic = is_physical_science_topic($topicFilter);
$levelFilter = $isPhysicalScienceTopic ? normalize_story_level_filter($rawLevelFilter) : '';
$physicalLevelOptions = physical_science_level_options();
$activeParentTopic = $isSpaceEarthGroup ? $spaceEarthGroupSlug : $topicFilter;

$classroomContext = classroom_current(stories_connect());
// Search is open to kids without signup; login remains available at /login for teachers.
$searchLocked = false;
$books = [];
$dbError = null;
$ratingSummaries = [];

if (!$searchLocked) {
    $pageCache = explore_page_cache_get($topicFilter, $searchQuery, $levelFilter);
    if ($pageCache !== null) {
        $books = $pageCache['books'];
        $ratingSummaries = $pageCache['ratings'];
    } else {
        cart_bootstrap();

        try {
            ensure_book_i18n_schema(stories_connect());
            $sql = "
                SELECT
                    b.book_id,
                    b.title,
                    b.title_es,
                    b.author_name,
                    b.description,
                    b.description_es,
                    b.science_element,
                    b.cover_image_url,
                    b.age_group,
                    b.book_format,
                    b.price_cents,
                    b.story_topic,
                    b.pdf_file_path_es,
                    GROUP_CONCAT(DISTINCT c.category_name ORDER BY c.category_name SEPARATOR ', ') AS categories
                FROM books b
                LEFT JOIN book_categories bc ON b.book_id = bc.book_id
                LEFT JOIN categories c ON bc.category_id = c.category_id
                WHERE b.status = 'approved'
            ";
            $params = [];
            if ($topicCategoryNames !== []) {
                if (count($topicCategoryNames) === 1) {
                    $sql .= ' AND c.category_name = ?';
                    $params[] = $topicCategoryNames[0];
                } else {
                    $placeholders = implode(',', array_fill(0, count($topicCategoryNames), '?'));
                    $sql .= " AND c.category_name IN ({$placeholders})";
                    foreach ($topicCategoryNames as $categoryName) {
                        $params[] = $categoryName;
                    }
                }
            }
            $orderBySql = 'b.created_at ASC, b.book_id ASC';
            if ($topicFilter !== '' && function_exists('topic_story_order_ids')) {
                $topicOrderIds = array_values(array_filter(array_map('intval', topic_story_order_ids($topicFilter))));
                if ($topicOrderIds !== []) {
                    $idList = implode(',', $topicOrderIds);
                    $orderBySql = "CASE WHEN b.book_id IN ({$idList}) THEN 0 ELSE 1 END ASC, FIELD(b.book_id, {$idList}) ASC, b.created_at ASC, b.book_id ASC";
                }
            }
            $sql .= "
                GROUP BY b.book_id
                ORDER BY {$orderBySql}
            ";
            $stmt = stories_connect()->prepare($sql);
            $stmt->execute($params);
            $books = $stmt->fetchAll();

            if ($levelFilter !== '') {
                $books = array_values(array_filter(
                    $books,
                    static function (array $book) use ($levelFilter): bool {
                        $bookLevel = story_level_for_book(
                            $book['categories'] ?? null,
                            (int) ($book['book_id'] ?? 0)
                        );
                        return $bookLevel === $levelFilter;
                    }
                ));
            }

            if ($searchQuery !== '') {
                $books = explore_books_filter_by_search($books, $searchQuery);
            }
            $books = filter_books_for_site_lang($books);
        } catch (PDOException $ex) {
            $dbError = 'The story library could not be loaded.';
            error_log($ex->getMessage());
        }

        $ratingSummaries = get_book_rating_summaries(stories_connect(), array_column($books, 'book_id'));
        explore_page_cache_set($topicFilter, $searchQuery, $books, $ratingSummaries, $levelFilter);
    }

    $books = filter_books_for_site_lang($books);
}

cart_bootstrap();
release_session_lock();

$hasFilters = $topicFilter !== '' || $searchQuery !== '' || $levelFilter !== '';
$topicTiles = home_topic_tiles();
$searchRedirect = app_url('search.php' . ($hasFilters ? '?' . http_build_query(array_filter([
    'topic' => $topicFilter !== '' ? $topicFilter : null,
    'level' => $levelFilter !== '' ? $levelFilter : null,
    'q' => $searchQuery !== '' ? $searchQuery : null,
])) : ''));
$levelChipLabel = static function (string $level): string {
    $key = 'search.level_' . strtolower($level);
    $translated = t($key);
    return $translated !== $key ? $translated : $level;
};
?>
<?php
if ($dbError === 'The story library could not be loaded.') {
    $dbError = t('search.load_error');
}
?>
<!DOCTYPE html>
<html lang="<?= e(html_lang_attr()) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=5, viewport-fit=cover">
    <title><?= e(site_page_title(t('search.title'))) ?></title>
    <?php render_stylesheet(); ?>
</head>
<body class="<?= body_class('explore-library-page search-page') ?>">
<?php render_fun_background(); ?>
<?php render_site_header('public'); ?>
<?php render_classroom_banner($classroomContext); ?>

<main class="container page-main page-main-compact">
    <h2 class="section-title section-title-compact"><?= e(t('search.title')) ?></h2>

    <?php if ($searchLocked): ?>
        <div class="empty-state empty-state-compact explore-locked-state" role="status">
            <p class="explore-locked-message">
                To explore more stories,
                <a href="<?= e(app_url('register.php?redirect=' . rawurlencode($searchRedirect))) ?>">Sign up</a>
                or
                <a href="<?= e(app_url('login.php?redirect=' . rawurlencode($searchRedirect))) ?>">login</a>.
            </p>
        </div>
    <?php else: ?>
    <section class="explore-search-panel" aria-label="<?= e(t('search.title')) ?>">
        <form class="search-form explore-search-form" method="get" action="<?= e(app_url('search.php')) ?>">
            <?php if ($topicFilter !== ''): ?>
                <input type="hidden" name="topic" value="<?= e($topicFilter) ?>">
            <?php endif; ?>
            <?php if ($levelFilter !== ''): ?>
                <input type="hidden" name="level" value="<?= e($levelFilter) ?>">
            <?php endif; ?>
            <label class="visually-hidden" for="story-search"><?= e(t('search.title')) ?></label>
            <input
                type="search"
                id="story-search"
                name="q"
                class="form-control explore-search-input"
                value="<?= e($searchQuery) ?>"
                placeholder="<?= e(t('search.placeholder')) ?>"
                autocomplete="off"
                autofocus
            >
            <button type="submit" class="btn btn-primary btn-sm explore-search-btn"><?= e(t('search.button')) ?></button>
            <?php if ($hasFilters): ?>
                <a href="<?= e(app_url('search.php')) ?>" class="btn btn-outline btn-sm"><?= e(t('search.clear')) ?></a>
            <?php endif; ?>
        </form>

        <div class="filter-chips explore-topic-chips" aria-label="<?= e(t('search.browse_topics')) ?>">
            <?php foreach ($topicTiles as $tile): ?>
                <?php
                $isActive = $activeParentTopic === $tile['slug'];
                $chipParams = ['topic' => $tile['slug']];
                if ($searchQuery !== '') {
                    $chipParams['q'] = $searchQuery;
                }
                $chipUrl = app_url('search.php?' . http_build_query($chipParams));
                ?>
                <a
                    href="<?= e($chipUrl) ?>"
                    class="filter-chip category-btn <?= e($tile['class']) ?><?= $isActive ? ' active' : '' ?>"
                ><?= e(topic_label($tile['slug'])) ?></a>
            <?php endforeach; ?>
        </div>

        <?php if ($isSpaceEarthGroup): ?>
            <div class="filter-chips explore-subtopic-chips" aria-label="<?= e(t('search.choose_space_earth')) ?>">
                <?php
                $subTopics = array_merge([$spaceEarthGroupSlug], $spaceEarthMembers);
                foreach ($subTopics as $subTopic):
                    $isSubActive = $topicFilter === $subTopic;
                    $subParams = ['topic' => $subTopic];
                    if ($searchQuery !== '') {
                        $subParams['q'] = $searchQuery;
                    }
                    $subUrl = app_url('search.php?' . http_build_query($subParams));
                    $subLabel = $subTopic === $spaceEarthGroupSlug
                        ? t('search.subtopic_all')
                        : topic_label($subTopic);
                    ?>
                    <a
                        href="<?= e($subUrl) ?>"
                        class="filter-chip explore-subtopic-chip<?= $isSubActive ? ' active' : '' ?>"
                    ><?= e($subLabel) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($isPhysicalScienceTopic): ?>
            <div class="filter-chips explore-subtopic-chips" aria-label="<?= e(t('search.choose_physical_level')) ?>">
                <?php foreach ($physicalLevelOptions as $levelOption):
                    $isLevelActive = $levelFilter === $levelOption;
                    $levelParams = ['topic' => physical_science_topic_slug(), 'level' => $levelOption];
                    if ($searchQuery !== '') {
                        $levelParams['q'] = $searchQuery;
                    }
                    $levelUrl = app_url('search.php?' . http_build_query($levelParams));
                    ?>
                    <a
                        href="<?= e($levelUrl) ?>"
                        class="filter-chip explore-subtopic-chip<?= $isLevelActive ? ' active' : '' ?>"
                    ><?= e($levelChipLabel($levelOption)) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($hasFilters): ?>
            <p class="explore-results-meta">
                <?php if ($topicFilter !== '' && $levelFilter !== '' && $searchQuery !== ''): ?>
                    <?= e(t('search.in_topic_level_matching', [
                        'topic' => topic_label($topicFilter),
                        'level' => $levelChipLabel($levelFilter),
                        'query' => $searchQuery,
                    ])) ?>
                <?php elseif ($topicFilter !== '' && $levelFilter !== ''): ?>
                    <?= e(t('search.about_topic_level', [
                        'topic' => topic_label($topicFilter),
                        'level' => $levelChipLabel($levelFilter),
                    ])) ?>
                <?php elseif ($topicFilter !== '' && $searchQuery !== ''): ?>
                    <?= e(t('search.in_topic_matching', ['topic' => topic_label($topicFilter), 'query' => $searchQuery])) ?>
                <?php elseif ($topicFilter !== ''): ?>
                    <?= e(t('search.about_topic', ['topic' => topic_label($topicFilter)])) ?>
                <?php else: ?>
                    <?= e(t('search.results_for', ['query' => $searchQuery])) ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </section>

    <?php if ($dbError): ?>
        <div class="alert alert-error"><?= e($dbError) ?></div>
    <?php elseif (empty($books)): ?>
        <div class="empty-state empty-state-compact">
            <?php if ($hasFilters): ?>
                <p><?= e(is_spanish() ? t('search.empty_spanish') : t('search.empty_filtered')) ?></p>
            <?php else: ?>
                <p><?= e(is_spanish() ? t('search.empty_spanish') : t('search.empty')) ?></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="story-grid story-grid-compact">
            <?php foreach ($books as $book): ?>
                <?php
                $display = book_card_display_fields($book);
                $cover = cover_image_src($book['cover_image_url'] ?? null, $display['title']);
                ?>
                <article class="story-card story-card-compact">
                    <?php render_story_card_cover((int) $book['book_id'], $cover, $display['title'], $searchRedirect); ?>
                    <div class="story-card-content">
                        <?php render_topic_tags($book['categories'] ?? '', $book['story_topic'] ?? null, (int) ($book['book_id'] ?? 0)); ?>
                        <h3 class="story-card-title"><?= e($display['title']) ?></h3>
                        <p class="story-card-desc"><?= e($display['description']) ?></p>
                        <div class="story-card-bottom">
                            <p class="story-card-meta"><?= e(t('search.by_ages', ['author' => $book['author_name'], 'ages' => $book['age_group']])) ?></p>
                            <?php
                            $cardRating = $ratingSummaries[(int) $book['book_id']] ?? null;
                            render_story_card_actions($book, $cardRating);
                            ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php endif; ?>
</main>

<?php render_site_footer(true); ?>
<?php if (!$searchLocked && $hasFilters): ?>
<script>
(function () {
    if (!window.posthog) { return; }
    <?php if ($searchQuery !== '' && $topicFilter !== ''): ?>
    posthog.capture('story_searched', {
        query: <?= json_encode($searchQuery) ?>,
        topic: <?= json_encode($topicFilter) ?>,
        result_count: <?= count($books) ?>,
    });
    <?php elseif ($searchQuery !== ''): ?>
    posthog.capture('story_searched', {
        query: <?= json_encode($searchQuery) ?>,
        result_count: <?= count($books) ?>,
    });
    <?php elseif ($topicFilter !== ''): ?>
    posthog.capture('topic_filtered', {
        topic: <?= json_encode($topicFilter) ?>,
        result_count: <?= count($books) ?>,
    });
    <?php endif; ?>
}());
</script>
<?php endif; ?>
</body>
</html>
