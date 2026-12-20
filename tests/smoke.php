<?php
declare(strict_types=1);

// forum-shop smoke test: stub RetroBB core, back Db with SQLite, drive the
// REAL bootstrap wiring (hooks + routes). Migration SQL is MySQL; the one
// AUTO_INCREMENT line is translated for SQLite. Run: docker run --rm -v
// $PWD:/p -w /p composer:2 php tests/smoke.php

namespace RetroBB\Core {
    class Hooks
    {
        /** @var array<string,callable[]> */
        public static array $actions = [];
        /** @var array<string,string[]> */
        public static array $templates = [];
        /** @var array<string,callable[]> */
        public static array $filters = [];
        public static function add_action(string $h, callable $cb, int $p = 10): void { self::$actions[$h][] = $cb; }
        public static function add_filter(string $h, callable $cb, int $p = 10): void { self::$filters[$h][] = $cb; }
        public static function add_template_hook(string $loc, string $file): void { self::$templates[$loc][] = $file; }
        public static function do_action(string $h, ...$args): void { foreach (self::$actions[$h] ?? [] as $cb) { $cb(...$args); } }
        public static function apply_filters(string $h, mixed $v, ...$args): mixed { foreach (self::$filters[$h] ?? [] as $cb) { $v = $cb($v, ...$args); } return $v; }
        public static function render_template_hook(string $loc, array $vars = []): void
        {
            foreach (self::$templates[$loc] ?? [] as $f) { extract($vars, EXTR_SKIP); require $f; }
        }
    }
    class Db
    {
        public static ?\PDO $pdo = null;
        public static function pdo(): \PDO { return self::$pdo; }
    }
    class Auth
    {
        public static ?array $user = null;
        public static function startSession(bool $c = true): bool { return true; }
        public static function user(): ?array { return self::$user; }
        public static function check(): bool { return self::$user !== null; }
        public static function isAdmin(): bool { return (self::$user['user_group'] ?? '') === 'admin'; }
        public static function isMod(): bool { return in_array(self::$user['user_group'] ?? '', ['admin', 'mod'], true); }
        public static function isVerified(): bool { return self::$user !== null && (int) (self::$user['email_verified'] ?? 1) === 1; }
    }
    class Csrf
    {
        public static bool $ok = true;
        public static function field(): string { return '<input type="hidden" name="csrf" value="t">'; }
        public static function verify(?string $t): bool { return self::$ok; }
    }
    class Router
    {
        public static string $path = '/';
        public static function currentPath(): string { return self::$path; }
    }
    class View
    {
        public static function partial(string $t, array $v = []): void { echo '<nav class="adminnav"></nav>'; }
        public static function render(string $t, array $v = [], ?string $l = 'layout'): void {}
    }
}

namespace RetroBB\Models {
    class User
    {
        public static function findByUsername(string $u): ?array
        {
            $st = \RetroBB\Core\Db::pdo()->prepare('SELECT * FROM users WHERE username = ?');
            $st->execute([$u]);
            $r = $st->fetch();
            return $r ?: null;
        }
    }
    class Topic
    {
        /** @var array<int,array> */
        public static array $topics = [];
        public static function find(int $id): ?array { return self::$topics[$id] ?? null; }
    }
    class Board
    {
        public static function index(): array { return $GLOBALS['board_index'] ?? []; }
    }
}

namespace {
    use ForumShop\Shop;
    use RetroBB\Core\Auth;
    use RetroBB\Core\Csrf;
    use RetroBB\Core\Db;
    use RetroBB\Core\Hooks;
    use RetroBB\Core\Router;

    function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
    function url(string $p): string { return $p; }
    function board_name(): string { return 'TestBB'; }
    function base_path(): string { return ''; }
    function plugin_setting(string $plugin, string $key, string $default = ''): string
    {
        return $GLOBALS['psettings'][$plugin . '.' . $key] ?? $default;
    }
    function redirect(string $u, int $c = 302): void { throw new TestRedirect($u); }
    class TestRedirect extends \Exception { public function __construct(public string $to) { parent::__construct('redirect:' . $to); } }
    class FakeRouter
    {
        /** @var array<int,array{0:string,1:string,2:callable}> */
        public array $routes = [];
        public function get(string $p, callable $h): void { $this->routes[] = ['GET', $p, $h]; }
        public function post(string $p, callable $h): void { $this->routes[] = ['POST', $p, $h]; }
    }

    $fail = 0;
    function check(string $name, bool $cond): void
    {
        global $fail;
        echo ($cond ? 'PASS' : 'FAIL') . " $name\n";
        if (!$cond) { $fail++; }
    }

    // --- fixture setup: DB + session for flash checks ---
    if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    Db::$pdo = $pdo;
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username VARCHAR(50), user_group VARCHAR(20) DEFAULT 'member')");
    $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, topic_id INT, user_id INT, body_bbcode TEXT)');
    $pdo->exec('CREATE TABLE settings (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT NOT NULL)');
    $sql = '';
    foreach (glob(dirname(__DIR__) . '/migrations/*.sql') ?: [] as $f) {
        // MySQL AUTO_INCREMENT has no SQLite equivalent; translate it.
        $sql .= str_replace('INT AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', (string) file_get_contents($f)) . "\n";
    }
    $pdo->exec($sql);
    $pdo->exec("INSERT INTO users (username, user_group) VALUES ('alice','member'),('bob','member'),('root','admin'),('carol','member')");
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (1,1,'hello')");
    \RetroBB\Models\Topic::$topics = [1 => ['id' => 1, 'forum_id' => 5]];

    require dirname(__DIR__) . '/bootstrap.php';
    $plug = basename(dirname(__DIR__)); // settings prefix follows the dir name

    $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/plugin.json'));
    check('plugin.json is a JSON object', $manifest instanceof \stdClass);
    check('manifest id matches the plugin folder',
          ($manifest->id ?? null) === 'forum-shop'
          && ($manifest->name ?? null) === 'forum-shop');
    check('manifest version is set',
          is_string($manifest->version ?? null) && $manifest->version !== '');

    check('routes registered', isset(Hooks::$actions['routes'][0]));
    $fr = new FakeRouter();
    Hooks::do_action('routes', $fr);
    $patterns = array_map(fn($r) => $r[0] . ' ' . $r[1], $fr->routes);
    check('shop+wallet+admin routes', in_array('GET #^/shop$#', $patterns) && in_array('GET #^/wallet$#', $patterns) && in_array('POST #^/wallet/gift$#', $patterns) && in_array('GET #^/shop/admin$#', $patterns) && in_array('POST #^/shop/buy$#', $patterns) && in_array('POST #^/shop/equip$#', $patterns) && in_array('POST #^/shop/admin$#', $patterns));
    check('display hooks registered', isset(Hooks::$templates['nav_links'], Hooks::$templates['userbox'], Hooks::$templates['profile_after'], Hooks::$templates['postbit_user']) && isset(Hooks::$filters['post_username_html']));
    check('lifecycle hooks registered', isset(Hooks::$actions['plugin_enabled'], Hooks::$actions['plugin_disabled']));

    // --- lifecycle: seed on enable ---
    check('starts unseeded', count(Shop::allItems()) === 0);
    Hooks::do_action('plugin_enabled', basename(dirname(__DIR__)));
    check('seeded on enable', count(Shop::allItems()) === 8);
    Shop::seed();
    Shop::seed();
    check('seed is idempotent', count(Shop::allItems()) === 8 && (int) $pdo->query("SELECT COUNT(*) FROM shop_items WHERE name='Gold Star'")->fetchColumn() === 1);

    // --- earn: topic ---
    Hooks::do_action('topic_created', 1);
    check('topic earn +10', Shop::balance(1) === 10);
    Hooks::do_action('topic_created', 1);
    check('topic earn idempotent', Shop::balance(1) === 10);

    // --- earn: reply with new rich args ---
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (1,2,'reply')");
    $pid2 = (int) $pdo->lastInsertId();
    Hooks::do_action('post_created', 1, $pid2, 2);
    check('reply earn +5 to bob', Shop::balance(2) === 5);
    Hooks::do_action('post_created', 1, $pid2, 2);
    check('reply earn idempotent', Shop::balance(2) === 5);
    // legacy single-arg call still pays the newest unawarded post
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (1,1,'again')");
    Hooks::do_action('post_created', 1);
    check('legacy fallback pays alice', Shop::balance(1) === 15);

    // --- daily ---
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
    Shop::maybeDaily();
    check('daily +2', Shop::balance(1) === 17);
    Shop::maybeDaily();
    check('daily once per day', Shop::balance(1) === 17);

    // --- configurable rates + currency ---
    $GLOBALS['psettings'] = [$plug . '.earn_topic' => '25'];
    check('rate override', Shop::rates()['topic'] === 25 && Shop::rates()['reply'] === 5);
    $GLOBALS['psettings'] = [];
    $GLOBALS['psettings'][$plug . '.currency'] = 'Coins';
    check('currency override', Shop::currency() === 'Coins');
    $GLOBALS['psettings'] = [];
    check('currency falls back', Shop::currency() === 'Credits');
    check('saveRates stores currency', Shop::saveRates(11, 6, 3, 'Coins')['ok'] && $pdo->query("SELECT `value` FROM settings WHERE `key`='" . $plug . ".currency'")->fetchColumn() === 'Coins');
    check('saveRates clears currency', Shop::saveRates(10, 5, 2, '')['ok'] && Shop::currency() === 'Credits' && (int) $pdo->query("SELECT COUNT(*) FROM settings WHERE `key`='" . $plug . ".currency'")->fetchColumn() === 0);
    check('currency too long rejected', !Shop::saveRates(10, 5, 2, str_repeat('x', 21))['ok']);

    // --- per-forum rates (isolated user carol, forum 7) ---
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (2,4,'carol here')");
    \RetroBB\Models\Topic::$topics[2] = ['id' => 2, 'forum_id' => 7];
    $GLOBALS['psettings'] = [$plug . '.forum_7_topic' => '30'];
    check('forum topic rate override', Shop::forumRate(7, 'topic') === 30 && Shop::forumRate(7, 'reply') === 5);
    Hooks::do_action('topic_created', 2);
    check('forum topic rate paid', Shop::balance(4) === 30);
    $GLOBALS['psettings'][$plug . '.forum_7_reply'] = '9';
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (2,4,'carol again')");
    $carolReply = (int) $pdo->lastInsertId();
    Hooks::do_action('post_created', 2, $carolReply, 4);
    check('forum reply rate paid', Shop::balance(4) === 39);
    $GLOBALS['psettings'] = [];
    check('forum rates fall back', Shop::forumRate(7, 'topic') === 10);
    check('saveForumRates stores override', Shop::saveForumRates([7 => 12], [])['ok']);
    check('saveForumRates rejects junk', !Shop::saveForumRates([7 => 9999], [])['ok']);

    // --- buy ---
    $items = Shop::allItems();
    $cheap = $items[0];
    check('grant +100', Shop::award(1, 100, 'grant') && Shop::balance(1) === 117);
    $r = Shop::buy(1, (int) $cheap['id']);
    check('buy ok, deducts', $r['ok'] && Shop::balance(1) === 117 - (int) $cheap['price']);
    $r = Shop::buy(1, (int) $cheap['id']);
    check('no double-buy, no charge', !$r['ok'] && Shop::balance(1) === 117 - (int) $cheap['price']);
    $pdo->prepare('INSERT INTO shop_items (kind,name,price,payload) VALUES (?,?,?,?)')->execute(['badge', 'Pricey', 999999, '']);
    $pid = (int) $pdo->lastInsertId();
    check('insufficient funds', !Shop::buy(2, $pid)['ok'] && Shop::balance(2) === 5);
    $GLOBALS['psettings'][$plug . '.currency'] = 'Coins';
    check('buy error uses currency name', (Shop::buy(2, $pid)['error'] ?? '') === 'Not enough Coins.');
    $GLOBALS['psettings'] = [];
    $pdo->exec("INSERT INTO users (username, user_group) VALUES ('dave','member')");
    $dave = (int) $pdo->lastInsertId();
    Shop::addItem('Freebie', 'badge', 0, '');
    $freeId = (int) $pdo->query("SELECT id FROM shop_items WHERE name='Freebie'")->fetchColumn();
    check('free item needs no wallet row', Shop::buy($dave, $freeId)['ok'] && Shop::balance($dave) === 0 && isset(Shop::ownedMap($dave)[$freeId]) && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id=$dave")->fetchColumn() === 0);

    // --- equip: one per kind, server-side flair ---
    $b1 = (int) $cheap['id'];
    $pdo->prepare('INSERT INTO shop_items (kind,name,price,payload) VALUES (?,?,?,?)')->execute(['badge', 'Second', 1, '']);
    $b2 = (int) $pdo->lastInsertId();
    Shop::buy(1, $b2);
    Shop::equip(1, $b1);
    Shop::equip(1, $b2);
    $map = Shop::flairFor(1);
    check('equip replaces same kind', $map['badges'] === ['Second']);
    Shop::equip(1, $b2);
    check('equip toggles off', Shop::flairFor(1)['badges'] === []);

    $eq = Shop::equip(1, $b1);
    check('equip success uses message key', ($eq['message'] ?? '') === 'Equipped.' && !isset($eq['error']));
    $batch = Shop::flairForMany([1, 2, 4]);
    check('batch flair loads many users', ($batch[1]['badges'] ?? []) === ['Gold Star'] && ($batch[2]['badges'] ?? []) === []);

    $html = Shop::usernameFlair('<a href="/members/alice.u1">alice</a>', ['user_id' => 1]);
    check('username filter adds star, keeps name', str_contains($html, 'shop-badge') && str_contains($html, '>alice</a>'));
    $html = Shop::usernameFlair('<a href="/members/alice.u1">alice</a>', ['id' => 1, 'username' => 'alice']);
    check('username filter accepts id-key rows', str_contains($html, 'shop-badge'));
    Auth::$user = ['id' => 2, 'username' => 'bob', 'user_group' => 'member'];
    ob_start();
    $post = ['user_id' => 1, 'username' => 'alice'];
    require dirname(__DIR__) . '/views/title.php';
    $html = (string) ob_get_clean();
    check('title partial shows balance without title', !str_contains($html, 'Sage') && str_contains($html, 'shop-pbal') && str_contains($html, '/wallet?to=alice'));
    Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
    ob_start();
    require dirname(__DIR__) . '/views/title.php';
    check('no gift link on own postbit', !str_contains((string) ob_get_clean(), '/wallet?to='));

    $pdo->prepare('INSERT INTO shop_items (kind,name,price,payload) VALUES (?,?,?,?)')->execute(['title', 'Sage', 1, '']);
    $t1 = (int) $pdo->lastInsertId();
    Shop::buy(1, $t1);
    Shop::equip(1, $t1);
    $pdo->prepare('INSERT INTO shop_items (kind,name,price,payload) VALUES (?,?,?,?)')->execute(['glow', 'Red', 1, '#ff0000']);
    $g1 = (int) $pdo->lastInsertId();
    Shop::buy(1, $g1);
    Shop::equip(1, $g1);
    $html = Shop::usernameFlair('<a href="/members/alice.u1">alice</a>', ['user_id' => 1]);
    check('glow colors name', str_contains($html, 'color:#ff0000'));
    ob_start();
    $post = ['user_id' => 1];
    require dirname(__DIR__) . '/views/title.php';
    check('title partial shows equipped title', str_contains((string) ob_get_clean(), 'Sage'));

    // --- display partials ---
    Router::$path = '/topic/x.t1';
    ob_start();
    Hooks::render_template_hook('nav_links', []);
    check('nav links partial', str_contains((string) ob_get_clean(), '/shop'));
    ob_start();
    Hooks::render_template_hook('userbox', ['user' => ['id' => 1]]);
    check('userbox chip shows balance', str_contains((string) ob_get_clean(), (string) Shop::balance(1)));
    ob_start();
    Hooks::render_template_hook('userbox', ['user' => null]);
    check('userbox chip hides for guests', trim((string) ob_get_clean()) === '');
    Auth::$user = ['id' => 2, 'username' => 'bob', 'user_group' => 'member'];
    ob_start();
    Hooks::render_template_hook('profile_after', ['profile' => ['id' => 1, 'username' => 'alice']]);
    $html = (string) ob_get_clean();
    check('profile card shows balance+flair', str_contains($html, 'Credits') && str_contains($html, 'Sage') && str_contains($html, '/wallet?to=alice'));
    Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
    ob_start();
    Hooks::render_template_hook('profile_after', ['profile' => ['id' => 1, 'username' => 'alice']]);
    check('no gift link on own profile', !str_contains((string) ob_get_clean(), '/wallet?to='));
    ob_start();
    Hooks::render_template_hook('admin_nav', []);
    check('admin nav partial links shop admin', str_contains((string) ob_get_clean(), '/shop/admin'));
    Router::$path = '/shop/admin';
    ob_start();
    Hooks::render_template_hook('admin_nav', []);
    check('admin nav active on shop pages', str_contains((string) ob_get_clean(), 'class="on"'));
    Router::$path = '/admin';
    ob_start();
    Hooks::render_template_hook('admin_nav', []);
    check('admin nav inactive elsewhere', !str_contains((string) ob_get_clean(), 'class="on"'));
    Router::$path = '/';
    ob_start();
    Hooks::render_template_hook('admin_dashboard', []);
    $html = (string) ob_get_clean();
    check('dashboard card shows totals', str_contains($html, 'dash-card') && str_contains($html, 'Credits in circulation'));

    // --- page handlers (no core layout in harness: raw content) ---
    Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
    ob_start();
    Shop::shopPage();
    check('shop page renders items', str_contains((string) ob_get_clean(), 'Gold Star'));
    ob_start();
    Shop::walletPage();
    check('wallet page shows history', str_contains((string) ob_get_clean(), 'purchase'));
    ob_start();
    $_GET['to'] = 'bob';
    Shop::walletPage();
    $html = (string) ob_get_clean();
    unset($_GET['to']);
    check('wallet prefills gift recipient + headings', str_contains($html, 'Send a gift') && str_contains($html, 'Recent transactions') && str_contains($html, 'value="bob"'));
    check('member options for autocomplete', in_array('alice', array_column(Shop::memberOptions(), 'username')) && str_contains($html, '<datalist'));
    Auth::$user = ['id' => 2, 'username' => 'bob', 'user_group' => 'member'];
    ob_start();
    Shop::adminPage();
    check('admin forbidden for members', http_response_code() === 403 || str_contains((string) ob_get_clean(), 'Forbidden'));
    Auth::$user = ['id' => 3, 'username' => 'root', 'user_group' => 'admin'];
    ob_start();
    Shop::adminPage();
    check('admin page renders', str_contains((string) ob_get_clean(), 'Manage Credits'));

    // --- CSRF fail on buy submit: no charge ---
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf' => 'bad', 'item_id' => $b2];
    Csrf::$ok = false;
    $before = Shop::balance(1);
    ob_start();
    Shop::buySubmit();
    $out = (string) ob_get_clean();
    check('CSRF mismatch, no charge', str_contains($out, 'CSRF mismatch') && Shop::balance(1) === $before);
    Csrf::$ok = true;

    // --- admin submit: grant + save_rates ---
    $_POST = ['csrf' => 't', 'shop_action' => 'grant', 'username' => 'bob', 'amount' => 40];
    try {
        Shop::adminSubmit();
        check('grant submit redirects', false);
    } catch (TestRedirect $e) {
        check('grant submit redirects', $e->to === '/shop/admin' && Shop::balance(2) === 45);
    }
    $_POST = ['csrf' => 't', 'shop_action' => 'grant', 'username' => 'bob', 'direction' => 'deduct', 'amount' => 5];
    try {
        Shop::adminSubmit();
        check('deduct submit redirects', false);
    } catch (TestRedirect $e) {
        check('deduct submit deducts', $e->to === '/shop/admin' && Shop::balance(2) === 40);
    }
    $ledger2 = Shop::ledgerFor(2);
    check('deduct logs deduct reason', ($ledger2[0]['reason'] ?? '') === 'deduct' && ($ledger2[1]['reason'] ?? '') === 'grant');
    check('deduct overdraft refused', !Shop::grant('bob', -1000)['ok'] && Shop::balance(2) === 40);

    // --- gifts: alice (64) -> bob (40) ---
    check('gift moves funds both ways', Shop::gift(1, 'bob', 10)['ok'] && Shop::balance(1) === 54 && Shop::balance(2) === 50);
    check('gift to self refused', !Shop::gift(1, 'alice', 1)['ok'] && Shop::balance(1) === 54);
    check('gift overdraft refused', !Shop::gift(1, 'bob', 99999)['ok'] && Shop::balance(1) === 54);
    check('gift to nobody refused', !Shop::gift(1, 'ghost', 1)['ok'] && Shop::balance(1) === 54);
    $_POST = ['csrf' => 't', 'username' => 'carol', 'amount' => 4];
    try {
        Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
        Shop::giftSubmit();
        check('gift submit redirects', false);
    } catch (TestRedirect $e) {
        check('gift submit sends gift', $e->to === '/wallet' && Shop::balance(1) === 50 && Shop::balance(4) === 43);
    }
    Auth::$user = ['id' => 3, 'username' => 'root', 'user_group' => 'admin'];
    $_POST = ['csrf' => 't', 'shop_action' => 'save_rates', 'earn_topic' => 11, 'earn_reply' => 6, 'earn_daily' => 3];
    try {
        Shop::adminSubmit();
    } catch (TestRedirect) {
    }
    check('rates persist to settings', $pdo->query("SELECT `value` FROM settings WHERE `key`='" . $plug . ".earn_topic'")->fetchColumn() === '11');
    $_POST = ['csrf' => 't', 'shop_action' => 'save_forum_rates', 'rate_topic' => [5 => 12], 'rate_reply' => [5 => 7]];
    try {
        Shop::adminSubmit();
        check('forum rates submit redirects', false);
    } catch (TestRedirect $e) {
        check('forum rates submit saves', $e->to === '/shop/admin' && $pdo->query("SELECT `value` FROM settings WHERE `key`='" . $plug . ".forum_5_topic'")->fetchColumn() === '12' && $pdo->query("SELECT `value` FROM settings WHERE `key`='" . $plug . ".forum_5_reply'")->fetchColumn() === '7');
    }

    // --- delete ---
    check('delete missing fails', !Shop::deleteItem(999999)['ok']);
    Shop::addItem('Deleteme', 'badge', 5, '');
    $delId = (int) $pdo->query("SELECT id FROM shop_items WHERE name='Deleteme'")->fetchColumn();
    check('buy doomed item', Shop::buy(2, $delId)['ok']);
    check('delete strips owners', Shop::deleteItem($delId)['ok'] && !isset(Shop::ownedMap(2)[$delId]));
    check('deleted item unbuyable', Shop::buy(2, $delId)['error'] === 'No such item.');
    check('bad glow rejected', !Shop::addItem('X', 'glow', 5, 'red')['ok']);

    // --- 002 self-heal: duplicate seed rows collapse to one ---
    $pdo->exec('DROP INDEX uniq_shop_items_kind_name');
    $pdo->exec("INSERT INTO shop_items (kind,name,price,payload) VALUES ('badge','Gold Star',50,'')");
    check('double-seed forced', (int) $pdo->query("SELECT COUNT(*) FROM shop_items WHERE kind='badge' AND name='Gold Star'")->fetchColumn() === 2);
    $stmts = explode(';', (string) file_get_contents(dirname(__DIR__) . '/migrations/002_shop.sql'));
    foreach ($stmts as $s) {
        if (stripos($s, 'DELETE') !== false && trim($s) !== '') {
            $pdo->exec($s);
        }
    }
    check('migration heals double-seed', (int) $pdo->query("SELECT COUNT(*) FROM shop_items WHERE kind='badge' AND name='Gold Star'")->fetchColumn() === 1);
    $pdo->exec('CREATE UNIQUE INDEX uniq_shop_items_kind_name ON shop_items (kind, name)');

    // --- award inside a foreign transaction joins it (live 500 regression) ---
    // Core fires earn hooks INSIDE its own transaction. The old code began
    // (boom: already active) then rolled back core's work, and core's commit
    // died with "no active transaction". Savepoints must leave it intact.
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO posts (topic_id, user_id, body_bbcode) VALUES (1,2,'outer-tx')");
    $txPid = (int) $pdo->lastInsertId();
    Hooks::do_action('post_created', 1, $txPid, 2);
    $pdo->commit();
    check('award joins foreign transaction', Shop::balance(2) === 50);

    // --- verification gate: pre-verification schema (no email_verified column) ---
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $pdo->exec("INSERT INTO users (username, user_group) VALUES ('erin','member')");
    $erin = (int) $pdo->lastInsertId();
    $daily = Shop::rates()['daily'];
    $currency = Shop::currency();
    Auth::$user = ['id' => 1, 'username' => 'alice', 'user_group' => 'member'];
    check('pre-column recipient treated verified', Shop::gift(1, 'erin', 3)['ok'] && Shop::balance($erin) === 3);
    check('sender with missing verification value treated verified', Shop::gift(1, 'erin', 2)['ok'] && Shop::balance($erin) === 5);
    $opts = array_column(Shop::memberOptions(200, true), 'username');
    check('pre-column autocomplete fallback lists everyone', in_array('erin', $opts, true) && in_array('alice', $opts, true));
    Auth::$user = ['id' => $erin, 'username' => 'erin', 'user_group' => 'member'];
    Shop::maybeDaily();
    check('missing verification value earns daily', Shop::balance($erin) === 5 + $daily);
    Shop::maybeDaily();
    check('missing verification value daily once', Shop::balance($erin) === 5 + $daily);

    // --- verification gate: email_verified column present (default verified) ---
    $pdo->exec('ALTER TABLE users ADD COLUMN email_verified INT DEFAULT 1');
    $pdo->exec("INSERT INTO users (username, user_group, email_verified) VALUES ('vera','member',1),('una','member',0),('uadmin','admin',0),('nina','member',0),('nora','member',NULL)");
    $vera = (int) $pdo->query("SELECT id FROM users WHERE username='vera'")->fetchColumn();
    $una = (int) $pdo->query("SELECT id FROM users WHERE username='una'")->fetchColumn();
    $uadmin = (int) $pdo->query("SELECT id FROM users WHERE username='uadmin'")->fetchColumn();
    $nina = (int) $pdo->query("SELECT id FROM users WHERE username='nina'")->fetchColumn();
    $nora = (int) $pdo->query("SELECT id FROM users WHERE username='nora'")->fetchColumn();
    $veraUser = ['id' => $vera, 'username' => 'vera', 'user_group' => 'member', 'email_verified' => 1];
    $unaUser = ['id' => $una, 'username' => 'una', 'user_group' => 'member', 'email_verified' => 0];
    $uadminUser = ['id' => $uadmin, 'username' => 'uadmin', 'user_group' => 'admin', 'email_verified' => 0];
    $aliceVerified = ['id' => 1, 'username' => 'alice', 'user_group' => 'member', 'email_verified' => 1];

    // admin grant/deduct on an unverified target still succeeds
    check('admin grant on unverified target succeeds', Shop::grant('una', 100)['ok'] && Shop::balance($una) === 100);
    check('admin deduct on unverified target succeeds', Shop::grant('una', -10)['ok'] && Shop::balance($una) === 90);

    // daily: unverified skipped with no ledger row; verified once; newly verified claims today
    Auth::$user = $unaUser;
    $unaLedger = (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn();
    Shop::maybeDaily();
    check('unverified daily skipped, no ledger row', Shop::balance($una) === 90 && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn() === $unaLedger && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una AND reason='daily'")->fetchColumn() === 0);
    Auth::$user = $veraUser;
    Shop::maybeDaily();
    Shop::maybeDaily();
    check('verified daily exactly once per day', Shop::balance($vera) === $daily && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $vera AND reason='daily'")->fetchColumn() === 1);
    Auth::$user = ['id' => $nina, 'username' => 'nina', 'user_group' => 'member', 'email_verified' => 0];
    Shop::maybeDaily();
    check('unverified nina earns no daily', Shop::balance($nina) === 0 && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $nina")->fetchColumn() === 0);
    $pdo->exec("UPDATE users SET email_verified = 1 WHERE id = $nina");
    Auth::$user = ['id' => $nina, 'username' => 'nina', 'user_group' => 'member', 'email_verified' => 1];
    Shop::maybeDaily();
    Shop::maybeDaily();
    check('newly verified claims today daily, no back pay', Shop::balance($nina) === $daily && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $nina AND reason='daily'")->fetchColumn() === 1);

    // gift domain refusals
    Auth::$user = $unaUser;
    $veraBal = Shop::balance($vera);
    $unaLedger = (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn();
    $veraStat = (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $vera")->fetchColumn();
    $r = Shop::gift($una, 'vera', 10);
    check('unverified sender gift refused, no change', !$r['ok'] && stripos((string) ($r['error'] ?? ''), 'verify') !== false && Shop::balance($una) === 90 && Shop::balance($vera) === $veraBal && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn() === $unaLedger && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $vera")->fetchColumn() === $veraStat);
    Auth::$user = $aliceVerified;
    $aliceBal = Shop::balance(1);
    $unaLedger = (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn();
    $r = Shop::gift(1, 'una', 10);
    check('unverified recipient gift refused with specific message', !$r['ok'] && str_contains((string) ($r['error'] ?? ''), 'una') && str_contains((string) ($r['error'] ?? ''), $currency) && str_contains((string) ($r['error'] ?? ''), 'has not verified') && Shop::balance(1) === $aliceBal && Shop::balance($una) === 90 && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn() === $unaLedger);
    $r = Shop::gift(1, 'vera', 10);
    check('verified sender to verified recipient still succeeds', $r['ok'] && Shop::balance(1) === $aliceBal - 10 && Shop::balance($vera) === $veraBal + 10);
    $r = Shop::gift(1, 'nora', 1);
    check('recipient with null verification value treated verified', $r['ok'] && Shop::balance($nora) === 1);

    // gift route: forged unverified POST, CSRF still enforced, verified control
    Auth::$user = $unaUser;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf' => 't', 'username' => 'vera', 'amount' => 5];
    $_SESSION['flash_error'] = 'old';
    $veraBal = Shop::balance($vera);
    try {
        Shop::giftSubmit();
        check('unverified gift submit redirects', false);
    } catch (TestRedirect $e) {
        check('unverified gift submit flashes verify + redirects to verify-email', $e->to === '/verify-email' && ($_SESSION['flash_error'] ?? '') !== 'old' && stripos((string) ($_SESSION['flash_error'] ?? ''), 'verify') !== false && Shop::balance($una) === 90 && Shop::balance($vera) === $veraBal);
    }
    Csrf::$ok = false;
    $_POST = ['csrf' => 'bad', 'username' => 'vera', 'amount' => 5];
    ob_start();
    Shop::giftSubmit();
    $out = (string) ob_get_clean();
    Csrf::$ok = true;
    check('unverified gift CSRF still enforced', str_contains($out, 'CSRF mismatch') && Shop::balance($una) === 90 && Shop::balance($vera) === $veraBal);
    Auth::$user = $aliceVerified;
    $_POST = ['csrf' => 't', 'username' => 'vera', 'amount' => 2];
    try {
        Shop::giftSubmit();
        check('verified gift submit redirects', false);
    } catch (TestRedirect $e) {
        check('verified gift submit still works', $e->to === '/wallet' && Shop::balance($vera) === $veraBal + 2);
    }
    $veraBal = Shop::balance($vera);

    // autocomplete + wallet read-only
    $opts = array_column(Shop::memberOptions(200, true), 'username');
    check('wallet autocomplete excludes unverified accounts', !in_array('una', $opts, true) && !in_array('uadmin', $opts, true) && in_array('vera', $opts, true));
    $allOpts = array_column(Shop::memberOptions(), 'username');
    check('admin member list still includes everyone', in_array('una', $allOpts, true) && in_array('uadmin', $allOpts, true));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Auth::$user = $unaUser;
    ob_start();
    Shop::walletPage();
    $html = (string) ob_get_clean();
    check('unverified wallet read-only + verify notice', str_contains($html, 'Wallet — 90') && str_contains($html, 'Recent transactions') && str_contains($html, 'deduct') && str_contains($html, '/verify-email') && !str_contains($html, '/wallet/gift') && !str_contains($html, 'Send a gift'));
    Auth::$user = $veraUser;
    ob_start();
    Shop::walletPage();
    $html = (string) ob_get_clean();
    check('verified wallet keeps gift form + filtered datalist', str_contains($html, 'Send a gift') && str_contains($html, '/wallet/gift') && str_contains($html, 'value="vera"') && !str_contains($html, 'value="una"') && !str_contains($html, 'value="uadmin"'));

    // shop page read-only + buy/equip domain
    Shop::addItem('Gate Badge', 'badge', 7, '');
    $gateId = (int) $pdo->query("SELECT id FROM shop_items WHERE name='Gate Badge'")->fetchColumn();
    Auth::$user = $unaUser;
    ob_start();
    Shop::shopPage();
    $html = (string) ob_get_clean();
    check('unverified shop shows items + notice, no controls', str_contains($html, 'Gold Star') && str_contains($html, 'Gate Badge') && str_contains($html, '/verify-email') && !str_contains($html, '/shop/buy') && !str_contains($html, '/shop/equip'));
    $unaLedger = (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn();
    $r = Shop::buy($una, $gateId);
    check('unverified buy refused, no change', !$r['ok'] && stripos((string) ($r['error'] ?? ''), 'verify') !== false && Shop::balance($una) === 90 && !isset(Shop::ownedMap($una)[$gateId]) && (int) $pdo->query("SELECT COUNT(*) FROM shop_ledger WHERE user_id = $una")->fetchColumn() === $unaLedger);
    $pdo->prepare('INSERT INTO shop_inventory (user_id, item_id, equipped) VALUES (?,?,0)')->execute([$una, $gateId]);
    $r = Shop::equip($una, $gateId);
    check('unverified equip refused, state unchanged', !$r['ok'] && stripos((string) ($r['error'] ?? ''), 'verify') !== false && (Shop::ownedMap($una)[$gateId] ?? -1) === 0);
    $pdo->prepare('UPDATE shop_inventory SET equipped = 1 WHERE user_id = ? AND item_id = ?')->execute([$una, $gateId]);
    $r = Shop::equip($una, $gateId);
    check('unverified unequip refused, state unchanged', !$r['ok'] && stripos((string) ($r['error'] ?? ''), 'verify') !== false && (Shop::ownedMap($una)[$gateId] ?? -1) === 1);
    Auth::$user = $veraUser;
    $veraBal = Shop::balance($vera);
    $r = Shop::buy($vera, $gateId);
    check('verified buy still succeeds', $r['ok'] && Shop::balance($vera) === $veraBal - 7 && (Shop::ownedMap($vera)[$gateId] ?? -1) === 0);
    $r = Shop::equip($vera, $gateId);
    check('verified equip still succeeds', $r['ok'] && ($r['message'] ?? '') === 'Equipped.' && (Shop::ownedMap($vera)[$gateId] ?? 0) === 1);
    $r = Shop::equip($vera, $gateId);
    check('verified unequip still succeeds', $r['ok'] && ($r['message'] ?? '') === 'Unequipped.' && (Shop::ownedMap($vera)[$gateId] ?? -1) === 0);
    ob_start();
    Shop::shopPage();
    $html = (string) ob_get_clean();
    check('verified shop keeps buy and equip controls', str_contains($html, '/shop/buy') && str_contains($html, '/shop/equip'));

    // buy/equip route handlers: forged unverified POSTs + verified controls
    Shop::addItem('Route Badge', 'badge', 3, '');
    $routeId = (int) $pdo->query("SELECT id FROM shop_items WHERE name='Route Badge'")->fetchColumn();
    Auth::$user = $unaUser;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $unaBal = Shop::balance($una);
    $unaInv = Shop::ownedMap($una);
    $_POST = ['csrf' => 't', 'item_id' => $routeId];
    $_SESSION['flash_error'] = 'old';
    try {
        Shop::buySubmit();
        check('unverified buy submit redirects', false);
    } catch (TestRedirect $e) {
        check('unverified buy submit flashes verify + redirects', $e->to === '/verify-email' && ($_SESSION['flash_error'] ?? '') !== 'old' && stripos((string) ($_SESSION['flash_error'] ?? ''), 'verify') !== false && Shop::balance($una) === $unaBal && Shop::ownedMap($una) === $unaInv);
    }
    Csrf::$ok = false;
    $_POST = ['csrf' => 'bad', 'item_id' => $routeId];
    ob_start();
    Shop::buySubmit();
    $out = (string) ob_get_clean();
    Csrf::$ok = true;
    check('unverified buy CSRF still enforced', str_contains($out, 'CSRF mismatch') && Shop::balance($una) === $unaBal && Shop::ownedMap($una) === $unaInv);
    $pdo->prepare('INSERT INTO shop_inventory (user_id, item_id, equipped) VALUES (?,?,0)')->execute([$una, $routeId]);
    $unaInv = Shop::ownedMap($una);
    $_POST = ['csrf' => 't', 'item_id' => $routeId];
    $_SESSION['flash_error'] = 'old';
    try {
        Shop::equipSubmit();
        check('unverified equip submit redirects', false);
    } catch (TestRedirect $e) {
        check('unverified equip submit flashes verify + redirects', $e->to === '/verify-email' && ($_SESSION['flash_error'] ?? '') !== 'old' && stripos((string) ($_SESSION['flash_error'] ?? ''), 'verify') !== false && Shop::ownedMap($una) === $unaInv);
    }
    Csrf::$ok = false;
    $_POST = ['csrf' => 'bad', 'item_id' => $routeId];
    ob_start();
    Shop::equipSubmit();
    $out = (string) ob_get_clean();
    Csrf::$ok = true;
    check('unverified equip CSRF still enforced', str_contains($out, 'CSRF mismatch') && Shop::ownedMap($una) === $unaInv);
    Auth::$user = $veraUser;
    $veraBal = Shop::balance($vera);
    $_POST = ['csrf' => 't', 'item_id' => $routeId];
    try {
        Shop::buySubmit();
        check('verified buy submit redirects', false);
    } catch (TestRedirect $e) {
        check('verified buy submit still works', $e->to === '/shop' && Shop::balance($vera) === $veraBal - 3 && isset(Shop::ownedMap($vera)[$routeId]));
    }
    $_POST = ['csrf' => 't', 'item_id' => $routeId];
    try {
        Shop::equipSubmit();
        check('verified equip submit redirects', false);
    } catch (TestRedirect $e) {
        check('verified equip submit still works', $e->to === '/shop' && (Shop::ownedMap($vera)[$routeId] ?? 0) === 1);
    }

    // gift links: hidden for unverified viewer, visible toward unverified recipient
    Auth::$user = $unaUser;
    ob_start();
    $post = ['user_id' => $vera, 'username' => 'vera'];
    require dirname(__DIR__) . '/views/title.php';
    $html = (string) ob_get_clean();
    check('unverified viewer sees no postbit gift link', !str_contains($html, '/wallet?to='));
    ob_start();
    Hooks::render_template_hook('profile_after', ['profile' => ['id' => $vera, 'username' => 'vera']]);
    $html = (string) ob_get_clean();
    check('unverified viewer sees no profile gift link', !str_contains($html, '/wallet?to='));
    Auth::$user = $aliceVerified;
    ob_start();
    $post = ['user_id' => $una, 'username' => 'una'];
    require dirname(__DIR__) . '/views/title.php';
    $html = (string) ob_get_clean();
    check('verified viewer sees postbit gift link to unverified recipient', str_contains($html, '/wallet?to=una'));
    ob_start();
    Hooks::render_template_hook('profile_after', ['profile' => ['id' => $una, 'username' => 'una']]);
    $html = (string) ob_get_clean();
    check('verified viewer sees profile gift link to unverified recipient', str_contains($html, '/wallet?to=una'));

    // flair already equipped keeps rendering after account becomes unverified
    $pdo->exec("UPDATE users SET email_verified = 0 WHERE id = $vera");
    $veraBal = Shop::balance($vera);
    check('unverified account keeps equipped flair', in_array('Route Badge', Shop::flairFor($vera)['badges'], true));
    $html = Shop::usernameFlair('<a href="/members/vera">vera</a>', ['user_id' => $vera]);
    check('unverified account badge renders on posts', str_contains($html, 'shop-badge'));
    Auth::$user = $aliceVerified;
    ob_start();
    Hooks::render_template_hook('profile_after', ['profile' => ['id' => $vera, 'username' => 'vera']]);
    $html = (string) ob_get_clean();
    check('unverified account profile renders flair + balance', str_contains($html, 'shop-badge') && str_contains($html, (string) $veraBal) && Shop::balance($vera) === $veraBal);
    $pdo->exec("UPDATE users SET email_verified = 1 WHERE id = $vera");

    // unverified admin keeps shop administration access and can manage unverified targets
    Auth::$user = $uadminUser;
    ob_start();
    Shop::adminPage();
    $html = (string) ob_get_clean();
    check('unverified admin opens shop admin', str_contains($html, 'Manage') && !str_contains($html, 'Forbidden'));
    check('admin picker lists unverified members', str_contains($html, 'value="una"') && str_contains($html, 'value="uadmin"'));
    $_POST = ['csrf' => 't', 'shop_action' => 'grant', 'username' => 'una', 'direction' => 'give', 'amount' => 5];
    $unaBal = Shop::balance($una);
    try {
        Shop::adminSubmit();
        check('unverified admin grant redirects', false);
    } catch (TestRedirect $e) {
        check('unverified admin grants unverified target', $e->to === '/shop/admin' && Shop::balance($una) === $unaBal + 5);
    }
    $_POST = ['csrf' => 't', 'shop_action' => 'grant', 'username' => 'una', 'direction' => 'deduct', 'amount' => 2];
    $unaBal = Shop::balance($una);
    try {
        Shop::adminSubmit();
        check('unverified admin deduct redirects', false);
    } catch (TestRedirect $e) {
        check('unverified admin deducts unverified target', $e->to === '/shop/admin' && Shop::balance($una) === $unaBal - 2);
    }

    // --- uninstall: must come last (drops tables) ---
    $countTables = fn() => (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('shop_wallet','shop_items','shop_inventory','shop_ledger')")->fetchColumn();
    Shop::onPluginUninstalled('some-other-plugin');
    check('uninstall ignores other plugins', $countTables() === 4);
    Hooks::do_action('plugin_uninstalled', $plug);
    check('uninstall drops shop tables', $countTables() === 0);

    echo $fail === 0 ? "ALL PASS\n" : "$fail FAILURES\n";
    exit($fail === 0 ? 0 : 1);
}
