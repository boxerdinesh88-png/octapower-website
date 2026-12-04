<?php
// Blog: /blog lists published posts, /blog?p=<slug> shows one post with share links and related posts. Posts are written in admin (Blog posts).
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/store.php';

$posts = array_values(array_filter(store('posts'), fn($p) => !empty($p['published'])));
$post = null;
if (isset($_GET['p'])) {
    foreach ($posts as $p) if ($p['slug'] === (string)$_GET['p']) $post = $p;
    if (!$post) http_response_code(404);
}

function blog_card(array $p, bool $featured = false): string {
    $url = '/blog?p=' . rawurlencode($p['slug']);
    $img = $p['image'] !== '' ? '/' . $p['image'] : '/assets/img/photos/team-sm.webp';
    return '<a href="' . h($url) . '" class="card card-img blog-card' . ($featured ? ' is-featured' : '') . '">'
        . '<div class="proj-img"><img src="' . h($img) . '" alt="' . h($p['title']) . '" loading="lazy">'
        . '<span class="blog-date"><b>' . date('d', $p['created']) . '</b>' . date('M Y', $p['created']) . '</span></div>'
        . '<div class="card-body"><small class="blog-meta">' . ($featured ? '<span class="blog-tag">Latest</span>' : '') . reading_time($p['body']) . ' min read</small>'
        . '<h3>' . h($p['title']) . '</h3><p>' . h(post_summary($p, $featured ? 260 : 150)) . '</p>'
        . '<span class="more">Read article ' . icon('arrow') . '</span></div></a>';
}

/** Up to $n other posts, most shared title/summary words first, then newest. */
function related_posts(array $post, array $posts, int $n = 3): array {
    $stop = ['with', 'from', 'that', 'this', 'your', 'have', 'what', 'about', 'into', 'their', 'octapower', 'more', 'over'];
    $words = function ($p) use ($stop) {
        preg_match_all('/[a-z0-9]{4,}/', strtolower($p['title'] . ' ' . $p['excerpt']), $m);
        return array_diff(array_unique($m[0]), $stop);
    };
    $mine = $words($post);
    $scored = [];
    foreach ($posts as $i => $p) if ($p['id'] !== $post['id']) $scored[] = ['score' => count(array_intersect($mine, $words($p))), 'i' => $i, 'post' => $p];
    usort($scored, fn($a, $b) => $a['score'] !== $b['score'] ? $b['score'] - $a['score'] : $a['i'] - $b['i']);
    return array_column(array_slice($scored, 0, $n), 'post');
}

if ($post) {
    $title = $post['title'];
    $desc = post_summary($post);
    $canon = SITE_URL . '/blog?p=' . rawurlencode($post['slug']);
    if ($post['image'] !== '') $ogImage = SITE_URL . '/' . $post['image'];
    $related = related_posts($post, $posts);
    $u = rawurlencode($canon);
    $t = rawurlencode($post['title']);
    $shares = [
        ['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' . $u],
        ['WhatsApp', 'https://wa.me/?text=' . $t . '%20' . $u],
        ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' . $u],
        ['X', 'https://twitter.com/intent/tweet?url=' . $u . '&text=' . $t],
        ['Email', 'mailto:?subject=' . $t . '&body=' . $u],
    ];
} else {
    $title = isset($_GET['p']) ? 'Post not found' : 'Blog';
    $desc = 'News, project updates and insights on infrastructure, power and EPC from OctaPower.';
}
require __DIR__ . '/includes/header.php';

if ($post):
    page_hero('Blog', h($post['title']), fmt_date($post['created']) . ' · ' . reading_time($post['body']) . ' min read · ' . SITE_NAME, 'team');
?>
<section class="sec">
  <article class="wrap post">
    <?php if ($post['image'] !== ''): ?><figure class="post-cover"><img src="/<?= h($post['image']) ?>" alt="<?= h($post['title']) ?>"></figure><?php endif; ?>
    <div class="post-body"><?= rich_text($post['body']) ?></div>
    <div class="post-foot">
      <a href="/blog" class="btn btn-sm btn-ghost-dark">← All articles</a>
      <div class="share"><span>Share</span>
        <?php foreach ($shares as [$name, $link]): ?><a href="<?= h($link) ?>" target="_blank" rel="noopener" aria-label="Share on <?= $name ?>"><?= $name ?></a><?php endforeach; ?>
      </div>
    </div>
  </article>
</section>
<?php if ($related): ?>
<section class="sec sec-alt">
  <div class="wrap">
    <div class="sec-head reveal" style="display:flex;justify-content:space-between;align-items:end;gap:20px;flex-wrap:wrap;max-width:none">
      <div><p class="eyebrow">Keep reading</p><h2 style="margin:0">Related articles</h2></div>
      <a href="/blog" class="btn btn-sm">All articles <?= icon('arrow') ?></a>
    </div>
    <div class="grid g3 stagger"><?php foreach ($related as $r) echo blog_card($r); ?></div>
  </div>
</section>
<?php endif; ?>
<?php else:
    page_hero('Blog', 'News &amp; <span class="grad-text">insights.</span>', 'Project updates, site stories and practical notes from our engineering teams.', 'team');
?>
<section class="sec">
  <div class="wrap">
    <?php if (isset($_GET['p'])): ?><p class="lead">That article could not be found. Here is everything we have published.</p><?php endif; ?>
    <?php if (!$posts): ?>
      <div class="card jobs-empty"><div class="ibox"><?= icon('gear') ?></div><p>New articles are on their way. Please check back soon.</p></div>
    <?php else: ?>
      <div class="grid g3 stagger blog-grid"><?php foreach ($posts as $i => $p) echo blog_card($p, $i === 0); ?></div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
