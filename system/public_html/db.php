<?php
$config = require __DIR__ . '/config.php';
// Gizli lokal ayarlar (məs. Gemini API açarı): git-ə düşmür, serverdə əl ilə yaradılır
if (is_file(__DIR__ . '/config.local.php')) {
    $config = array_replace($config, (array)require __DIR__ . '/config.local.php');
}
date_default_timezone_set($config['timezone'] ?? 'Asia/Baku');

// Sxem versiyası: cədvəl/sütun/indeks əlavə edəndə artır. Sxem yalnız versiya dəyişəndə qurulur (settings.schema),
// yoxsa hər sorğuda (feed 3 saniyədən bir, agent poll-u, Jarvis) 40-a yaxın CREATE/ALTER işləyirdi.
const SCHEMA_VERSION = 11;

function db(): PDO
{
    static $pdo = null;
    global $config;
    if ($pdo) {
        return $pdo;
    }
    $c = $config['db'];
    $pdo = new PDO($c['dsn'], $c['user'] ?? null, $c['pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $sqlite = str_starts_with($c['dsn'], 'sqlite');
    if ($sqlite) {
        $pdo->exec('PRAGMA busy_timeout = 3000');
        // WAL yalnız config db.wal=true ilə: köhnə kodda açıq qalan oxuma kursorları WAL-da "database is locked" (köhnəlmiş snapshot) verir.
        // Söndürülübsə və fayl WAL-dadırsa, klassik rejimə qaytar (journal_mode faylda saxlanır).
        try {
            $jm = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
            if (!empty($c['wal']) && $jm !== 'wal') {
                $pdo->exec('PRAGMA journal_mode = WAL');
            } elseif (empty($c['wal']) && $jm === 'wal') {
                $pdo->exec('PRAGMA journal_mode = DELETE');
            }
        } catch (Throwable $e) {
        }
    }
    try {
        $v = $pdo->query("SELECT v FROM settings WHERE k = 'schema'")->fetchColumn();
    } catch (Throwable $e) {
        $v = false;                                          // settings cədvəli hələ yoxdur: ilk işə düşmə
    }
    if ((string)$v !== (string)SCHEMA_VERSION) {
        db_migrate($pdo, $sqlite, $config);
    }
    return $pdo;
}

/** Bütün cədvəllər, sütunlar və indekslər (idempotent). Sonda settings.schema = SCHEMA_VERSION yazılır. */
function db_migrate(PDO $pdo, bool $sqlite, array $config): void
{
    $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY';
    $key = $sqlite ? '' : ', KEY idx_created (created_at)';
    $pdo->exec("CREATE TABLE IF NOT EXISTS events (
        id $id,
        user VARCHAR(64) NOT NULL,
        session_id VARCHAR(64) NOT NULL,
        project VARCHAR(128) NOT NULL,
        event VARCHAR(32) NOT NULL,
        tool VARCHAR(64) NOT NULL DEFAULT '',
        summary TEXT NOT NULL,
        created_at INT NOT NULL $key
    )");
    if ($sqlite) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_created ON events (created_at)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
        user VARCHAR(64) NOT NULL,
        session_id VARCHAR(64) NOT NULL,
        project VARCHAR(128) NOT NULL,
        cwd VARCHAR(512) NOT NULL DEFAULT '',
        status VARCHAR(16) NOT NULL,
        last_prompt TEXT NOT NULL,
        last_summary TEXT NOT NULL,
        edits INT NOT NULL DEFAULT 0,
        tool_count INT NOT NULL DEFAULT 0,
        started_at INT NOT NULL,
        updated_at INT NOT NULL,
        PRIMARY KEY (user, session_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS commands (
        id $id,
        user VARCHAR(64) NOT NULL,
        project VARCHAR(128) NOT NULL,
        prompt TEXT NOT NULL,
        status VARCHAR(16) NOT NULL,
        result TEXT NOT NULL,
        created_at INT NOT NULL,
        started_at INT NOT NULL,
        finished_at INT NOT NULL
    )");
    try {
        $pdo->exec("ALTER TABLE commands ADD COLUMN images TEXT NOT NULL DEFAULT ''");   // prompta əlavə şəkillər: JSON fayl adları (data/cmdimg/)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS agents (
        user VARCHAR(64) NOT NULL PRIMARY KEY,
        last_seen INT NOT NULL
    )");
    try {
        $pdo->exec('ALTER TABLE agents ADD COLUMN claude_ok INT NOT NULL DEFAULT 1');
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec("ALTER TABLE agents ADD COLUMN projects TEXT NOT NULL DEFAULT ''");   // agentin icazəli proyekt qovluqları (ping ilə gəlir)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec('ALTER TABLE agents ADD COLUMN auto_tasks INT NOT NULL DEFAULT 1');   // 1 = lövhədə ona təyin olunan tapşırıqlar avtomatik agentinə gedir
    } catch (Throwable $e) {
        // sütun artıq var
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        name VARCHAR(64) NOT NULL PRIMARY KEY,
        token_hash VARCHAR(64) NOT NULL,
        pass_hash VARCHAR(255) NOT NULL,
        role VARCHAR(16) NOT NULL,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS aliases (
        src VARCHAR(128) NOT NULL PRIMARY KEY,
        dst VARCHAR(128) NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tasks (
        id $id,
        project VARCHAR(128) NOT NULL,
        title VARCHAR(200) NOT NULL,
        details TEXT NOT NULL,
        assignee VARCHAR(64) NOT NULL,
        creator VARCHAR(64) NOT NULL,
        status VARCHAR(16) NOT NULL,
        command_id INT NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL,
        done_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS file_edits (
        project VARCHAR(128) NOT NULL,
        file VARCHAR(300) NOT NULL,
        user VARCHAR(64) NOT NULL,
        ts INT NOT NULL,
        PRIMARY KEY (project, file, user)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS alerts (
        id $id,
        project VARCHAR(128) NOT NULL,
        file VARCHAR(300) NOT NULL,
        user_a VARCHAR(64) NOT NULL,
        user_b VARCHAR(64) NOT NULL,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS presence (
        user VARCHAR(64) NOT NULL PRIMARY KEY,
        last_seen INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id $id,
        from_user VARCHAR(64) NOT NULL,
        to_user VARCHAR(64) NOT NULL,
        body TEXT NOT NULL,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS plans (
        id $id,
        project VARCHAR(128) NOT NULL,
        kind VARCHAR(16) NOT NULL,
        title VARCHAR(200) NOT NULL,
        details TEXT NOT NULL,
        status VARCHAR(16) NOT NULL,
        creator VARCHAR(64) NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    try {
        $pdo->exec("ALTER TABLE commands ADD COLUMN creator VARCHAR(64) NOT NULL DEFAULT ''");   // komandanı kim göndərib (uzaqdan göndərilibsə sahibindən fərqli)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec('ALTER TABLE commands ADD COLUMN fresh INT NOT NULL DEFAULT 0');   // 1 = əvvəlki söhbəti davam etdirmə, sıfırdan başla
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec("ALTER TABLE commands ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'prompt'");   // prompt | task (lövhə tapşırığının icrası) | review (başqa agentin yoxlaması)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec('ALTER TABLE commands ADD COLUMN chat INT NOT NULL DEFAULT 0');   // söhbət: söhbətin ilk komandasının id-si (agent Claude sessiyasını söhbət üzrə saxlayır); 0 = söhbətsiz (öz agentinə / lövhə)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec("ALTER TABLE commands ADD COLUMN perm VARCHAR(12) NOT NULL DEFAULT ''");   // Claude Code rejimi: plan | auto | manual | acceptEdits ('' = acceptEdits)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    // Köhnə uzaq komandalar söhbətlərə bölünür: eyni sahib + göndərən + proyekt = bir söhbət (agent sessiyanı əvvəl belə saxlayırdı)
    $old = $pdo->query("SELECT user, creator, project, MIN(id) AS first FROM commands WHERE chat = 0 AND creator != '' GROUP BY user, creator, project")->fetchAll();
    foreach ($old as $o) {
        $pdo->prepare("UPDATE commands SET chat = ? WHERE chat = 0 AND user = ? AND creator = ? AND project = ?")
            ->execute([(int)$o['first'], $o['user'], $o['creator'], $o['project']]);
    }
    try {
        $pdo->exec('ALTER TABLE tasks ADD COLUMN rounds INT NOT NULL DEFAULT 0');   // avtomatik yoxlama dövrələri (FAIL → düzəliş → yenidən yoxlama), limit var
    } catch (Throwable $e) {
        // sütun artıq var
    }
    try {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN verdict VARCHAR(16) NOT NULL DEFAULT ''");   // son yoxlamanın nəticəsi: pass | fail | unsynced | error
    } catch (Throwable $e) {
        // sütun artıq var
    }
    // Desktop Universe: kompüterin sahibi başqalarına öz Claude Code-una komanda göndərməyə icazə verir (mode: approve = hər dəfə təsdiq, auto = avtomatik)
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_grants (
        owner VARCHAR(64) NOT NULL,
        grantee VARCHAR(64) NOT NULL,
        mode VARCHAR(8) NOT NULL,
        created_at INT NOT NULL,
        PRIMARY KEY (owner, grantee)
    )");
    // Ratsiya: bas-danış səs klipləri (qısa ömürlü, fayl data/radio/ içində) və ratsiyası açıq olanlar
    $pdo->exec("CREATE TABLE IF NOT EXISTS radio (
        id $id,
        user VARCHAR(64) NOT NULL,
        target VARCHAR(64) NOT NULL,
        file VARCHAR(64) NOT NULL,
        mime VARCHAR(32) NOT NULL,
        dur REAL NOT NULL DEFAULT 0,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS radio_presence (
        user VARCHAR(64) NOT NULL PRIMARY KEY,
        last_seen INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_fail (
        ip VARCHAR(64) NOT NULL,
        ts INT NOT NULL
    )");
    try {
        $pdo->exec('ALTER TABLE tasks ADD COLUMN due_at INT NOT NULL DEFAULT 0');   // tapşırığın son tarixi (0 = yoxdur)
    } catch (Throwable $e) {
        // sütun artıq var
    }
    // İstifadəçilərin öz planetləri (proyekt adı kimi də işləyir: tapşırıq və plan bu ada yazıla bilər)
    $pdo->exec("CREATE TABLE IF NOT EXISTS worlds (
        id $id,
        name VARCHAR(128) NOT NULL,
        owner VARCHAR(64) NOT NULL,
        surface INT NOT NULL DEFAULT 0,
        hue INT NOT NULL DEFAULT 200,
        ring INT NOT NULL DEFAULT 0,
        size INT NOT NULL DEFAULT 2,
        descr TEXT NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    // Hər istifadəçinin öz kosmik gəmisi: görünüş + deadline
    $pdo->exec("CREATE TABLE IF NOT EXISTS ships (
        user VARCHAR(64) NOT NULL PRIMARY KEY,
        name VARCHAR(60) NOT NULL,
        model VARCHAR(16) NOT NULL,
        color VARCHAR(9) NOT NULL,
        accent VARCHAR(9) NOT NULL,
        deadline INT NOT NULL DEFAULT 0,
        mission VARCHAR(200) NOT NULL DEFAULT '',
        updated_at INT NOT NULL
    )");
    // MCP peykləri: əl ilə qeyd olunan inteqrasiyalar (proyekt boşdursa günəşin ətrafında fırlanır)
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_sats (
        id $id,
        name VARCHAR(64) NOT NULL,
        project VARCHAR(128) NOT NULL,
        descr TEXT NOT NULL,
        owner VARCHAR(64) NOT NULL,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS prompts (
        id $id,
        owner VARCHAR(64) NOT NULL,
        title VARCHAR(200) NOT NULL,
        body TEXT NOT NULL,
        tags VARCHAR(200) NOT NULL DEFAULT '',
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS meetings (
        id $id,
        title VARCHAR(200) NOT NULL,
        agenda TEXT NOT NULL,
        starts_at INT NOT NULL,
        minutes INT NOT NULL,
        attendees TEXT NOT NULL,
        creator VARCHAR(64) NOT NULL,
        created_at INT NOT NULL
    )");
    // Jarvis (səsli agent): istifadəçi üzrə gündəlik istifadə (saniyə)
    $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_usage (
        user VARCHAR(64) NOT NULL,
        day VARCHAR(10) NOT NULL,
        seconds INT NOT NULL,
        PRIMARY KEY (user, day)
    )");
    // Jarvis HUD: Claude Code tapşırığının canlı gedişatı (agent bildirir) və missiya bağlantısı
    foreach ([
        "ALTER TABLE commands ADD COLUMN progress TEXT NOT NULL DEFAULT ''",     // JSON: {step, files[], pct, at} — agent stream-json-dan yeniləyir
        'ALTER TABLE commands ADD COLUMN mission_id INT NOT NULL DEFAULT 0',      // hansı missiyanın addımıdır (0 = tək tapşırıq)
        'ALTER TABLE commands ADD COLUMN step INT NOT NULL DEFAULT 0',            // missiyada addım nömrəsi
    ] as $q) {
        try {
            $pdo->exec($q);
        } catch (Throwable $e) {
            // sütun artıq var
        }
    }
    // Jarvis missiyaları: böyük hədəf → addımlar (paralel/ardıcıl Claude Code tapşırıqları)
    $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_missions (
        id $id,
        user VARCHAR(64) NOT NULL,
        title VARCHAR(200) NOT NULL,
        goal TEXT NOT NULL,
        steps TEXT NOT NULL,
        status VARCHAR(16) NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    // Jarvis protokolları: adlı makrolar ("House Party Protocol" və s.)
    $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_protocols (
        id $id,
        owner VARCHAR(64) NOT NULL,
        name VARCHAR(100) NOT NULL,
        descr TEXT NOT NULL,
        steps TEXT NOT NULL,
        shared INT NOT NULL DEFAULT 1,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    // Qalan işlər (yapışqan siyahı, bütün səhifələrdə): komandanın unudulmamalı iri işləri, alt bəndlərlə
    $hadRoadmap = true;
    try {
        $pdo->query('SELECT 1 FROM roadmap LIMIT 1');
    } catch (Throwable $e) {
        $hadRoadmap = false;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS roadmap (
        id $id,
        parent_id INT NOT NULL DEFAULT 0,
        title VARCHAR(300) NOT NULL,
        owners VARCHAR(200) NOT NULL DEFAULT '',
        done INT NOT NULL DEFAULT 0,
        sort INT NOT NULL DEFAULT 0,
        creator VARCHAR(64) NOT NULL DEFAULT '',
        done_by VARCHAR(64) NOT NULL DEFAULT '',
        done_at INT NOT NULL DEFAULT 0,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    if (!$hadRoadmap) {                      // ilk dəfə: komandanın başlanğıc siyahısı
        $ins = $pdo->prepare('INSERT INTO roadmap (parent_id, title, owners, sort, creator, created_at, updated_at) VALUES (?,?,?,?,?,?,?)');
        $t = time();
        $add = function (int $parent, string $title, string $owners, int $sort) use ($ins, $pdo, $t): int {
            $ins->execute([$parent, $title, $owners, $sort, 'system', $t, $t]);
            return (int)$pdo->lastInsertId();
        };
        $add(0, 'Neo', 'Askar', 1);
        $add(0, 'Students panel beautifying', 'Emil', 2);
        $pl = $add(0, 'Planet', '', 3);
        $add($pl, 'Education integration', 'Askar', 1);
        $add($pl, 'Students integration', 'Emil', 2);
        $add($pl, 'Jarvis', 'Emil', 3);
        $add($pl, "Claude chat (Who's Claude, Project, Session)", 'Askar', 4);
        $add(0, 'Trading with Claude Code sessions', 'Askar,Emil', 4);
        $add(0, 'Organic AI Dropshipping (find a product or create one, make it viral with organic AI videos on social media)', 'Askar,Emil', 5);
        $add(0, 'Social media management panel, also with video generation', 'Askar,Emil', 6);
        $add(0, 'YouTube long and short videos automation', 'Askar,Emil', 7);
        $add(0, 'Dopamine explosion projects that trigger users to buy with a strong buy rate', 'Askar,Emil', 8);
    }
    // Test Planet: proyekt üzrə test ssenariləri (keçdi / xəta / yoxlanmayıb)
    $pdo->exec("CREATE TABLE IF NOT EXISTS tests (
        id $id,
        project VARCHAR(128) NOT NULL,
        title VARCHAR(200) NOT NULL,
        steps TEXT NOT NULL,
        status VARCHAR(8) NOT NULL,
        note TEXT NOT NULL,
        creator VARCHAR(64) NOT NULL,
        tested_by VARCHAR(64) NOT NULL DEFAULT '',
        tested_at INT NOT NULL DEFAULT 0,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS meeting_posts (
        id $id,
        meeting_id INT NOT NULL,
        user VARCHAR(64) NOT NULL,
        body TEXT NOT NULL,
        created_at INT NOT NULL
    )");
    // İndekslər: agent növbəsi (user+status), tapşırıq ↔ komanda, proyekt üzrə hadisələr (feed ?project=), açıq tapşırıqlar
    foreach ([
        'idx_cmd_user_status' => 'commands (user, status)',
        'idx_cmd_chat' => 'commands (chat)',
        'idx_tasks_cmd' => 'tasks (command_id)',
        'idx_tasks_status' => 'tasks (status, updated_at)',
        'idx_events_project' => 'events (project, id)',
        'idx_events_session' => 'events (session_id, id)',   // code.php: bir sessiyanın hadisələri
    ] as $name => $on) {
        try {
            $pdo->exec("CREATE INDEX " . ($sqlite ? 'IF NOT EXISTS ' : '') . "$name ON $on");
        } catch (Throwable $e) {
            // indeks artıq var (MySQL-də IF NOT EXISTS yoxdur)
        }
    }
    // ===== Jarvis Ultra (v5): real-time hadisə şini, gecikmə ölçüləri, icazə relesi, audit, cədvəllər =====
    $pdo->exec("CREATE TABLE IF NOT EXISTS rt_events (
        id $id,
        type VARCHAR(40) NOT NULL,
        user VARCHAR(64) NOT NULL DEFAULT '',
        project VARCHAR(128) NOT NULL DEFAULT '',
        ref INT NOT NULL DEFAULT 0,
        data TEXT NOT NULL,
        created_at INT NOT NULL
    )");
    try { $pdo->exec('CREATE INDEX rt_events_user_id ON rt_events (user, id)'); } catch (Throwable $e) {}
    $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_latency (
        id $id,
        user VARCHAR(64) NOT NULL,
        kind VARCHAR(40) NOT NULL,
        ref INT NOT NULL DEFAULT 0,
        said_at BIGINT NOT NULL DEFAULT 0,
        start_at BIGINT NOT NULL DEFAULT 0,
        first_at BIGINT NOT NULL DEFAULT 0,
        done_at BIGINT NOT NULL DEFAULT 0,
        meta TEXT NOT NULL,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS approvals (
        id $id,
        user VARCHAR(64) NOT NULL,
        session_id VARCHAR(128) NOT NULL DEFAULT '',
        project VARCHAR(128) NOT NULL DEFAULT '',
        tool VARCHAR(128) NOT NULL DEFAULT '',
        input TEXT NOT NULL,
        status VARCHAR(16) NOT NULL,
        decided_by VARCHAR(64) NOT NULL DEFAULT '',
        reason TEXT NOT NULL,
        created_at INT NOT NULL,
        decided_at INT NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_audit (
        id $id,
        user VARCHAR(64) NOT NULL,
        tool VARCHAR(64) NOT NULL,
        tier VARCHAR(8) NOT NULL DEFAULT '',
        args TEXT NOT NULL,
        result TEXT NOT NULL,
        ok INT NOT NULL DEFAULT 1,
        created_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schedules (
        id $id,
        owner VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL,
        rule VARCHAR(60) NOT NULL,
        protocol VARCHAR(100) NOT NULL DEFAULT '',
        project VARCHAR(128) NOT NULL DEFAULT '',
        prompt TEXT NOT NULL,
        enabled INT NOT NULL DEFAULT 1,
        last_run INT NOT NULL DEFAULT 0,
        created_at INT NOT NULL
    )");
    // MEDIA universi: hər istifadəçinin öz fal.ai açarı (brauzerə heç vaxt getmir) və generasiyaları (media.php)
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_keys (
        user VARCHAR(64) NOT NULL PRIMARY KEY,
        fal_key TEXT NOT NULL,
        updated_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_gens (
        id $id,
        user VARCHAR(64) NOT NULL,
        model VARCHAR(160) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        prompt TEXT NOT NULL,
        params TEXT NOT NULL,
        request_id VARCHAR(80) NOT NULL DEFAULT '',
        status_url VARCHAR(400) NOT NULL DEFAULT '',
        response_url VARCHAR(400) NOT NULL DEFAULT '',
        status VARCHAR(12) NOT NULL,
        result TEXT NOT NULL,
        error TEXT NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    try { $pdo->exec('CREATE INDEX media_gens_user ON media_gens (user, id)'); } catch (Throwable $e) { /* indeks artıq var */ }
    // MEDIA Timeline: komandanın video layihələri (brauzer redaktoru və Claude MCP eyni JSON-u redaktə edir), versiyalar, aktivlər
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_projects (
        id $id,
        owner VARCHAR(64) NOT NULL,
        title VARCHAR(160) NOT NULL,
        timeline TEXT NOT NULL,
        version INT NOT NULL DEFAULT 1,
        updated_by VARCHAR(64) NOT NULL DEFAULT '',
        created_at INT NOT NULL,
        updated_at INT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_project_versions (
        id $id,
        project_id INT NOT NULL,
        version INT NOT NULL,
        timeline TEXT NOT NULL,
        author VARCHAR(64) NOT NULL,
        note VARCHAR(200) NOT NULL DEFAULT '',
        created_at INT NOT NULL
    )");
    try { $pdo->exec('CREATE INDEX media_pv_proj ON media_project_versions (project_id, version)'); } catch (Throwable $e) { /* indeks artıq var */ }
    $pdo->exec("CREATE TABLE IF NOT EXISTS media_assets (
        id $id,
        user VARCHAR(64) NOT NULL,
        url VARCHAR(400) NOT NULL,
        type VARCHAR(12) NOT NULL,
        name VARCHAR(160) NOT NULL DEFAULT '',
        size INT NOT NULL DEFAULT 0,
        project_id INT NOT NULL DEFAULT 0,
        kind VARCHAR(12) NOT NULL DEFAULT 'upload',
        created_at INT NOT NULL
    )");
    foreach ([
        "ALTER TABLE presence ADD COLUMN uni VARCHAR(16) NOT NULL DEFAULT ''",          // istifadəçinin hazırda baxdığı univers (student qəhrəmanları üçün)
        "ALTER TABLE worlds ADD COLUMN style TEXT NOT NULL DEFAULT ''",                // JSON: planetin əlavə görünüş seçimləri (world.php world_style)
        "ALTER TABLE commands ADD COLUMN model VARCHAR(40) NOT NULL DEFAULT ''",      // '' = agentin default-u; opus | sonnet | haiku
        "ALTER TABLE commands ADD COLUMN mode VARCHAR(16) NOT NULL DEFAULT ''",       // '' | plan (yalnız plan, kod dəyişmə)
        "ALTER TABLE commands ADD COLUMN said_at BIGINT NOT NULL DEFAULT 0",          // ms: istifadəçi əmri dediyi an (gecikmə ölçüsü)
        "ALTER TABLE agents ADD COLUMN profile VARCHAR(16) NOT NULL DEFAULT ''",      // agentin icazə profili: basic | dev | ops | full
        "ALTER TABLE agents ADD COLUMN caps TEXT NOT NULL DEFAULT ''",                // JSON: claude versiyası, MCP serverləri, warm sessiyalar və s.
    ] as $q) {
        try { $pdo->exec($q); } catch (Throwable $e) { /* sütun artıq var */ }
    }
    // İlk işə düşəndə config.php-dəki istifadəçiləri köçür (birinci admin olur, parolu köhnə ümumi paroldur)
    if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0 && !empty($config['users'])) {
        $first = true;
        foreach ($config['users'] as $tok => $name) {
            $pdo->prepare('INSERT INTO users (name, token_hash, pass_hash, role, created_at) VALUES (?,?,?,?,?)')
                ->execute([$name, hash('sha256', (string)$tok),
                    password_hash((string)($config['dashboard_password'] ?? bin2hex(random_bytes(6))), PASSWORD_DEFAULT),
                    $first ? 'admin' : 'member', time()]);
            $first = false;
        }
    }
    $e = $pdo->prepare("SELECT 1 FROM settings WHERE k = 'schema'");
    $e->execute();
    if ($e->fetchColumn()) {
        $pdo->prepare("UPDATE settings SET v = ? WHERE k = 'schema'")->execute([(string)SCHEMA_VERSION]);
    } else {
        $pdo->prepare("INSERT INTO settings (k, v) VALUES ('schema', ?)")->execute([(string)SCHEMA_VERSION]);
    }
}

function token_user(): ?string
{
    $t = $_SERVER['HTTP_X_TEAM_TOKEN'] ?? '';
    if ($t === '') {
        return null;
    }
    // studentlər hook/agent işlətmir: onların hadisələri komanda kainatına düşməsin
    $st = db()->prepare("SELECT name FROM users WHERE token_hash = ? AND role != 'student'");
    $st->execute([hash('sha256', $t)]);
    $n = $st->fetchColumn();
    return $n === false ? null : (string)$n;
}

/* ---------- Prompt faylları (şəkil və s.): brauzerdən yüklənir, agent cmdimg.php ilə götürür ---------- */
const CMD_IMG_MAX = 6;                      // bir prompta ən çox fayl
const CMD_IMG_BYTES = 10 * 1024 * 1024;     // hər fayl üçün maksimum ölçü
const CMD_IMG_TTL = 7 * 86400;              // bu müddətdən köhnə fayllar silinir
const CMD_IMG_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
/** Şəkildən başqa icazəli uzantılar (brauzerə həmişə endirmə kimi verilir, açılmır). */
const CMD_FILE_EXTS = ['pdf', 'txt', 'md', 'csv', 'tsv', 'json', 'xml', 'yaml', 'yml', 'log', 'ini', 'toml', 'sql',
    'html', 'htm', 'css', 'js', 'ts', 'tsx', 'jsx', 'vue', 'php', 'py', 'rb', 'go', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'rs', 'sh',
    'svg', 'zip', 'docx', 'xlsx', 'pptx', 'doc', 'xls', 'ppt', 'odt', 'ods', 'rtf'];

/** Şəkillərin qovluğu (data/ içində, birbaşa URL ilə açılmır; yalnız cmdimg.php verir). Yaradıla bilmirsə null. */
function cmdimg_dir(): ?string
{
    $dir = __DIR__ . '/data/cmdimg';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return null;
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

/** Fayl adı yalnız bizim yaratdığımız formadadırsa true: şəkil "<hex>.png", digər fayl "<hex>-<orijinal ad>.<uzantı>". */
function cmdimg_name_ok(string $f): bool
{
    if (preg_match('/^[a-f0-9]{24}\.(png|jpg|gif|webp)$/', $f)) {
        return true;
    }
    return (bool)preg_match('/^[a-f0-9]{24}-[A-Za-z0-9_.-]{1,60}\.([a-z0-9]{1,5})$/', $f, $m) && in_array($m[1], CMD_FILE_EXTS, true);
}

/**
 * Prompta əlavə faylları yoxlayıb data/cmdimg/ qovluğuna saxlayır; saxlanan adları qaytarır. Xəta olsa cavab verib çıxır.
 * Şəkillər məzmununa görə yoxlanır (uzantıya yox); digər fayllar uzantı siyahısına görə.
 */
function cmdfile_save(?array $files): array
{
    if (!$files || !isset($files['name']) || !is_array($files['name'])) {
        return [];
    }
    $n = count($files['name']);
    if ($n > CMD_IMG_MAX) {
        json_out(['error' => 'Ən çox ' . CMD_IMG_MAX . ' fayl göndərmək olar'], 400);
    }
    $dir = cmdimg_dir();
    if ($dir === null) {
        json_out(['error' => 'Fayl qovluğu yaradıla bilmədi'], 500);
    }
    $mb = intdiv(CMD_IMG_BYTES, 1024 * 1024);
    $saved = [];
    $fail = function (string $msg, int $code = 400) use (&$saved, $dir) {
        foreach ($saved as $f) {
            @unlink($dir . '/' . $f);
        }
        json_out(['error' => $msg], $code);
    };
    for ($i = 0; $i < $n; $i++) {
        $err = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $fail(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? "Fayl çox böyükdür (ən çox $mb MB)" : 'Fayl yüklənmədi');
        }
        $tmp = (string)$files['tmp_name'][$i];
        $size = (int)$files['size'][$i];
        if ($size < 1 || $size > CMD_IMG_BYTES || !is_uploaded_file($tmp)) {
            $fail("Fayl boş olmamalı və $mb MB-dan böyük olmamalıdır");
        }
        $orig = (string)$files['name'][$i];
        $ext = strtolower((string)pathinfo($orig, PATHINFO_EXTENSION));
        $info = @getimagesize($tmp);
        $img = $info ? (CMD_IMG_TYPES[$info['mime']] ?? null) : null;
        if ($img !== null && $ext !== 'svg') {
            $name = bin2hex(random_bytes(12)) . '.' . $img;
        } elseif (in_array($ext, CMD_FILE_EXTS, true)) {
            $base = trim((string)preg_replace('/[^A-Za-z0-9_.-]+/', '_', pathinfo($orig, PATHINFO_FILENAME)), '._') ?: 'fayl';
            $name = bin2hex(random_bytes(12)) . '-' . substr($base, 0, 60) . '.' . $ext;
        } else {
            $fail(in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) ? 'Şəkil faylı zədəlidir' : ($ext === '' ? 'Uzantısız fayl qəbul olunmur' : "'.$ext' faylı qəbul olunmur"));
        }
        if (!@move_uploaded_file($tmp, $dir . '/' . $name)) {
            $fail('Fayl saxlanmadı', 500);
        }
        $saved[] = $name;
    }
    return $saved;
}

/** Köhnə promptların şəkillərini silir (arabir çağırılır). */
function cmdimg_cleanup(PDO $pdo): void
{
    $dir = cmdimg_dir();
    if ($dir === null) {
        return;
    }
    $q = $pdo->prepare("SELECT id, images FROM commands WHERE images != '' AND created_at < ?");
    $q->execute([time() - CMD_IMG_TTL]);
    foreach ($q->fetchAll() as $r) {
        foreach ((array)json_decode((string)$r['images'], true) as $f) {
            if (is_string($f) && cmdimg_name_ok($f)) {
                @unlink($dir . '/' . $f);
            }
        }
        $pdo->prepare("UPDATE commands SET images = '' WHERE id = ?")->execute([$r['id']]);
    }
}

/** Ratsiya kliplərinin qovluğu (data/ içində, yalnız radio.php verir). Yaradıla bilmirsə null. */
function radio_dir(): ?string
{
    $dir = __DIR__ . '/data/radio';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return null;
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

/* ---------- Lövhə tapşırığı → agent: prompt və avtomatik icra ---------- */
/** Lövhə tapşırığından Claude Code promptu (əl ilə "▶ Claude ilə" və avtomatik icra eyni mətni işlədir). */
function task_command_prompt(array $t): string
{
    return "Tapşırıq: " . $t['title'] . "\n\n" . trim((string)$t['details']) . "\n\n"
        . "Bu tapşırığı bu proyektdə yerinə yetir. Fayl dəyişikliyi və əsas git əmrləri (status, pull, add, commit) icazəlidir. Qalan terminal əmrləri (test, quraşdırma, push) bloklana bilər: lazım olsa, əl ilə nəyi işlətmək lazım olduğunu sonda yaz. İşi bitirəndə nə etdiyini qısa yaz.";
}

/** Agentin bildirdiyi proyekt qovluqları (ping ilə gəlir; sətir-sətir saxlanır). Agent heç qoşulmayıbsa null. */
function agent_projects(PDO $pdo, string $user): ?array
{
    $st = $pdo->prepare('SELECT projects FROM agents WHERE user = ?');
    $st->execute([$user]);
    $raw = $st->fetchColumn();
    return $raw === false ? null : array_values(array_filter(explode("\n", (string)$raw), 'strlen'));
}

/** Proyektin panel adı və onun köhnə qovluq adları (aliases: ad dəyişibsə). */
function project_names(PDO $pdo, string $project): array
{
    $al = $pdo->prepare('SELECT src FROM aliases WHERE dst = ?');
    $al->execute([$project]);
    return array_merge([$project], $al->fetchAll(PDO::FETCH_COLUMN));
}

/** Agentin növbəsindəki işlərin sayı (təsdiq gözləyən + növbədə + işləyən). Limit: AGENT_QUEUE_MAX. */
const AGENT_QUEUE_MAX = 5;
function agent_queue_len(PDO $pdo, string $user): int
{
    $c = $pdo->prepare("SELECT COUNT(*) FROM commands WHERE user = ? AND status IN ('pending','queued','running')");
    $c->execute([$user]);
    return (int)$c->fetchColumn();
}

/** İstifadəçinin agenti bu proyektin qovluğunu bildiribmi? (panel adı → qovluq adı alias-ları da sayılır). Agent siyahı göndərməyibsə false. */
function agent_has_project(PDO $pdo, string $user, string $project): bool
{
    $allowed = agent_projects($pdo, $user);
    return $allowed ? (bool)array_intersect(project_names($pdo, $project), $allowed) : false;
}

/**
 * Tapşırığı icraçının agentinə avtomatik göndərir (agentlər lövhəni özləri işləsin):
 * icraçının agenti var, avtomatik rejim açıqdır, proyekt onun kompüterində qurulub və növbə dolu deyil.
 * Uğurlu olsa tapşırıq "İşləyir"ə keçir və komandanın id-si qayıdır; yoxsa null (tapşırıq "Gözləyir"də qalır, əl ilə göndərilə bilər).
 */
function auto_run_task(PDO $pdo, array $t, int $now): ?int
{
    if (($t['status'] ?? '') !== 'todo') {
        return null;
    }
    $ag = $pdo->prepare('SELECT auto_tasks FROM agents WHERE user = ?');
    $ag->execute([$t['assignee']]);
    $auto = $ag->fetchColumn();
    if ($auto === false || (int)$auto !== 1 || !agent_has_project($pdo, $t['assignee'], $t['project'])) {
        return null;
    }
    if (agent_queue_len($pdo, $t['assignee']) >= AGENT_QUEUE_MAX) {
        return null;
    }
    $cid = queue_command($pdo, $t['assignee'], $t['project'], task_command_prompt($t), 'task', $now);
    $pdo->prepare("UPDATE tasks SET status = 'doing', command_id = ?, updated_at = ?, verdict = '' WHERE id = ?")->execute([$cid, $now, $t['id']]);
    return $cid;
}

/** Agentə təzə söhbətdə bir komanda qoyur (avtomatik, göndərən yoxdur). Komandanın id-sini qaytarır. */
function queue_command(PDO $pdo, string $user, string $project, string $prompt, string $kind, int $now): int
{
    $pdo->prepare("INSERT INTO commands (user, project, prompt, status, result, created_at, started_at, finished_at, creator, fresh, kind) VALUES (?,?,?,?,?,?,?,?,'',1,?)")
        ->execute([$user, $project, mb_substr($prompt, 0, 4000), 'queued', '', $now, 0, 0, $kind]);
    return (int)$pdo->lastInsertId();
}

/* ---------- Avtomatik yoxlama: iş bitəndə başqa agent müstəqil yoxlayır, keçsə "Bitdi", keçməsə iradlarla icraçıya qayıdır ---------- */
const REVIEW_ROUNDS = 2;          // ən çox bu qədər FAIL → düzəliş → yenidən yoxlama; sonra insan baxır

/** Yoxlayıcı agent: proyekti olan, avtomatik rejimi açıq, onlayn və icraçıdan fərqli bir agent (növbəsi ən boş olan). Yoxdursa null. */
function pick_reviewer(PDO $pdo, string $project, string $exclude): ?string
{
    $q = $pdo->query('SELECT user, last_seen FROM agents WHERE auto_tasks = 1');
    $best = null;
    $bestLoad = 99;
    $now = time();
    foreach ($q->fetchAll() as $a) {
        if ($a['user'] === $exclude || $now - (int)$a['last_seen'] > 30 || !agent_has_project($pdo, $a['user'], $project)) {
            continue;
        }
        $load = agent_queue_len($pdo, $a['user']);
        if ($load < AGENT_QUEUE_MAX && $load < $bestLoad) {
            $best = $a['user'];
            $bestLoad = $load;
        }
    }
    return $best;
}

/** Yoxlayıcı üçün prompt. $remote: başqa kompüterdədir (əvvəl pull etməli, dəyişiklik yoxdursa UNSYNCED). */
function review_prompt(array $t, string $implResult, string $implementer, bool $remote): string
{
    $p = "Kod yoxlaması (review): \"" . $t['title'] . "\"\n\nTapşırıq:\n" . trim((string)$t['details']) . "\n\n"
        . "İcraçı ($implementer) belə hesabat verib:\n" . trim(mb_substr($implResult, 0, 2500)) . "\n\n"
        . "Sən müstəqil yoxlayıcısan: hesabata inanma, özün yoxla. ";
    if ($remote) {
        $p .= "Əvvəlcə `git pull` et (yalnız fast-forward). Hesabatdakı dəyişikliklər bu klonda yoxdursa (push olunmayıb), heç nə etmə və cavabın ilk sətri \"VERDICT: UNSYNCED\" olsun. ";
    }
    $p .= "`git status`, `git diff`, `git log` və faylları oxuyaraq tapşırığın həqiqətən və düzgün yerinə yetirildiyini, aydın səhv və ya yarımçıq yerin qalmadığını yoxla. Heç bir faylı dəyişmə.\n\n"
        . "Cavabın İLK sətri mütləq bunlardan biri olsun: \"VERDICT: PASS\" və ya \"VERDICT: FAIL\". Sonra 3-6 cümlə əsaslandırma; FAIL-dirsə düzəldilməli olanları maddə-maddə, konkret fayl və sətirlə yaz.";
    return $p;
}

/** Yoxlayıcının iradlarından sonra icraçıya düzəliş promptu. */
function fix_prompt(array $t, string $review, string $reviewer): string
{
    return task_command_prompt($t) . "\n\nYoxlayıcı ($reviewer) işə baxıb və bu iradları yazıb, onları düzəlt (əvvəlki dəyişikliklər qovluqdadır):\n" . trim(mb_substr($review, 0, 2500));
}

/** Nəticədən qərar: pass | fail | unsynced | '' (tapılmadı). */
function parse_verdict(string $result): string
{
    return preg_match('/VERDICT\s*:\s*\**\s*(PASS|FAIL|UNSYNCED)/iu', $result, $m) ? strtolower($m[1]) : '';
}

/**
 * Tapşırıq üçün yoxlama başladır: mümkünsə başqa agent (fərqli kompüter, əvvəl pull edir), yoxsa icraçının öz agenti təzə söhbətdə.
 * $selfOnly = true: yalnız icraçının agenti (UNSYNCED-dən sonra). Qaytarır: yoxlayıcının adı və ya null (heç bir agent yoxdur).
 */
function start_review(PDO $pdo, array $t, string $implResult, int $now, bool $selfOnly = false): ?string
{
    $reviewer = $selfOnly ? null : pick_reviewer($pdo, $t['project'], $t['assignee']);
    $remote = $reviewer !== null;
    if ($reviewer === null) {
        $ag = $pdo->prepare('SELECT auto_tasks FROM agents WHERE user = ?');
        $ag->execute([$t['assignee']]);
        $auto = $ag->fetchColumn();
        if ($auto === false || (int)$auto !== 1 || !agent_has_project($pdo, $t['assignee'], $t['project'])) {
            return null;
        }
        $reviewer = $t['assignee'];
    }
    $cid = queue_command($pdo, $reviewer, $t['project'], review_prompt($t, $implResult, $t['assignee'], $remote), 'review', $now);
    emit_event($pdo, 'command.queued', $reviewer, $t['project'], $cid, ['id' => $cid, 'project' => $t['project'], 'prompt' => 'Yoxlama: ' . mb_substr($t['title'], 0, 200), 'kind' => 'review']);
    $pdo->prepare("UPDATE tasks SET status = 'review', command_id = ?, updated_at = ?, verdict = '' WHERE id = ?")->execute([$cid, $now, $t['id']]);
    return $reviewer;
}

/**
 * Agent komandanı bitirəndə lövhə tapşırığını irəli aparır (agent.php finish çağırır):
 *  task   done → yoxlamaya göndər (agent yoxdursa insan yoxlasın); failed → "Gözləyir"ə qayıdır
 *  review PASS → "Bitdi"; FAIL → dövrə limiti içində iradlarla icraçıya düzəliş; UNSYNCED → icraçının öz agenti yoxlasın; nəticəsiz → insan baxsın
 */
function advance_task(PDO $pdo, int $cid, string $user, string $status, string $result, int $now): void
{
    $cq = $pdo->prepare('SELECT kind FROM commands WHERE id = ?');
    $cq->execute([$cid]);
    $kind = (string)$cq->fetchColumn();
    $tq = $pdo->prepare('SELECT * FROM tasks WHERE command_id = ?');
    $tq->execute([$cid]);
    $t = $tq->fetch();
    if (!$t) {
        return;
    }
    $who = "{$t['assignee']} · {$t['project']}";
    if ($kind === 'review' && $t['status'] === 'review') {
        $v = $status === 'done' ? parse_verdict($result) : 'error';
        if ($v === 'pass') {
            $pdo->prepare("UPDATE tasks SET status = 'done', done_at = ?, updated_at = ?, verdict = 'pass' WHERE id = ?")->execute([$now, $now, $t['id']]);
            notify_later("✅ Yoxlamadan keçdi, bitdi: {$t['title']}\n$who · yoxladı: $user");
        } elseif ($v === 'fail' && (int)$t['rounds'] < REVIEW_ROUNDS) {
            $fid = queue_command($pdo, $t['assignee'], $t['project'], fix_prompt($t, $result, $user), 'task', $now);
            emit_event($pdo, 'command.queued', $t['assignee'], $t['project'], $fid, ['id' => $fid, 'project' => $t['project'], 'prompt' => 'Düzəliş: ' . mb_substr($t['title'], 0, 200), 'kind' => 'task']);
            $pdo->prepare("UPDATE tasks SET status = 'doing', command_id = ?, rounds = rounds + 1, updated_at = ?, verdict = 'fail' WHERE id = ?")->execute([$fid, $now, $t['id']]);
            notify_later("🔁 Yoxlama keçmədi, düzəlişə göndərildi (" . ((int)$t['rounds'] + 1) . "/" . REVIEW_ROUNDS . "): {$t['title']}\n$who · yoxladı: $user");
        } elseif ($v === 'unsynced' && $user !== $t['assignee'] && start_review($pdo, $t, $result, $now, true) !== null) {
            $pdo->prepare("UPDATE tasks SET verdict = 'unsynced' WHERE id = ?")->execute([$t['id']]);
        } else {                                       // FAIL limiti doldu / nəticə yoxdur / xəta: insan baxsın
            $pdo->prepare("UPDATE tasks SET verdict = ?, updated_at = ? WHERE id = ?")->execute([$v === '' ? 'error' : $v, $now, $t['id']]);
            notify_later("👀 İnsan yoxlaması lazımdır: {$t['title']}\n$who · agent yoxlaması: " . ($v ?: 'nəticəsiz'));
        }
        return;
    }
    if ($t['status'] !== 'doing' || $t['assignee'] !== $user) {
        return;
    }
    if ($status === 'done') {                           // iş bitdi → müstəqil yoxlama
        $rev = start_review($pdo, $t, $result, $now);
        notify_later($rev ? "🤖 Claude işi bitirdi, $rev-in agenti yoxlayır: {$t['title']}\n$who" : "🤖 Claude işi bitirdi, yoxlamada: {$t['title']}\n$who");
        if (!$rev) {
            $pdo->prepare("UPDATE tasks SET status = 'review', updated_at = ? WHERE id = ?")->execute([$now, $t['id']]);
        }
    } else {                                            // alınmadı → "Gözləyir"ə qayıdır ki, kartda xəta görünsün və yenidən göndərilə bilsin
        $pdo->prepare("UPDATE tasks SET status = 'todo', updated_at = ? WHERE id = ?")->execute([$now, $t['id']]);
        notify_later("⚠ Claude tapşırığı bacarmadı: {$t['title']}\n$who");
    }
}

/* ---------- Studentlər: ayrıca univers, yalnız öz universlərini görürlər ---------- */
function is_student(?array $me): bool
{
    return $me !== null && $me['role'] === 'student';
}

/** Komanda hissələri (tapşırıq, plan, mesaj, agent və s.) studentlərə bağlıdır */
function deny_student(?array $me): void
{
    if (is_student($me)) {
        json_out(['error' => 'Bu bölmə studentlər üçün bağlıdır'], 403);
    }
}

function student_names(PDO $pdo): array
{
    return $pdo->query("SELECT name FROM users WHERE role = 'student' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

/** Hər studentin öz planeti olur (yoxdursa yaradılır, adı studentin adıdır). Planetin id-sini qaytarır. */
function ensure_student_planet(PDO $pdo, string $name): int
{
    $st = $pdo->prepare('SELECT id FROM worlds WHERE owner = ? ORDER BY id ASC LIMIT 1');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $dup = $pdo->prepare('SELECT 1 FROM worlds WHERE LOWER(name) = LOWER(?)');
    $pname = $name;
    for ($i = 2; ; $i++) {
        $dup->execute([$pname]);
        if (!$dup->fetchColumn()) {
            break;
        }
        $pname = $name . ' ' . $i;
    }
    $h = hexdec(substr(hash('sha256', $name), 0, 6));
    $now = time();
    $pdo->prepare('INSERT INTO worlds (name, owner, surface, hue, ring, size, descr, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$pname, $name, $h % 6, $h % 360, ($h >> 8) % 2, 2, '', $now, $now]);
    return (int)$pdo->lastInsertId();
}

function auth_boot(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']),
        ]);
        session_start();
    }
}

function session_user(): ?array
{
    if (empty($_SESSION['ok']) || empty($_SESSION['user'])) {
        return null;
    }
    return ['name' => (string)$_SESSION['user'], 'role' => (string)($_SESSION['role'] ?? 'member')];
}

const EDIT_TOOLS = ['Edit', 'Write', 'MultiEdit', 'NotebookEdit'];

function setting_get(string $k): string
{
    $st = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? '' : (string)$v;
}

function setting_set(string $k, string $v): void
{
    $pdo = db();
    $e = $pdo->prepare('SELECT 1 FROM settings WHERE k = ?');
    $e->execute([$k]);
    if ($e->fetchColumn()) {
        $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([$v, $k]);
    } else {
        $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
    }
}

/** Telegram qrupuna mesaj göndərir (token və chat id ayarlanıbsa). Uğurludursa true. */
function notify(string $text): bool
{
    $tok = setting_get('tg_token');
    $chat = setting_get('tg_chat');
    if ($tok === '' || $chat === '') {
        return false;
    }
    $url = 'https://api.telegram.org/bot' . $tok . '/sendMessage';
    $body = http_build_query(['chat_id' => $chat, 'text' => mb_substr($text, 0, 3500), 'disable_web_page_preview' => 1]);
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $r = curl_exec($c);
        $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
        return $r !== false && $code === 200;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $body, 'timeout' => 5]]);
    return @file_get_contents($url, false, $ctx) !== false;
}

/** Cavab istifadəçiyə qayıtdıqdan SONRA göndərir (gecikdirməsin). */
/** Real-time hadisə şininə yaz (events.php SSE ilə brauzerə, agent.php long-poll ilə agentə dərhal çatır).
 *  type: command.queued|command.started|command.progress|command.done|approval.new|approval.decided|ops.result|session.update|...
 *  user: hadisə kimə aiddir ('' = hamıya). data: kiçik massiv (JSON, ≤ 8 KB). Səhv olsa susur: əsas iş pozulmamalıdır. */
function emit_event(PDO $pdo, string $type, string $user = '', string $project = '', int $ref = 0, array $data = []): void
{
    try {
        $j = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        if (strlen($j) > 8192) {
            $j = json_encode(['truncated' => true] + array_intersect_key($data, array_flip(['id', 'status', 'step', 'pct', 'title'])), JSON_UNESCAPED_UNICODE) ?: '{}';
        }
        $pdo->prepare('INSERT INTO rt_events (type, user, project, ref, data, created_at) VALUES (?,?,?,?,?,?)')->execute([$type, $user, $project, $ref, $j, time()]);
        if (random_int(1, 200) === 1) {                     // arabir köhnə hadisələri təmizlə (1 gündən köhnə)
            $pdo->prepare('DELETE FROM rt_events WHERE created_at < ?')->execute([time() - 86400]);
        }
    } catch (Throwable $e) {
        error_log('emit_event: ' . $e->getMessage());
    }
}

function notify_later(string $text): void
{
    register_shutdown_function(function () use ($text) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        }
        try {
            notify($text);
        } catch (Throwable $e) {
        }
    });
}

function report_window(string $day): array
{
    if ($day === 'yesterday') {
        $s = strtotime('yesterday 00:00');
        return [$s, $s + 86400];
    }
    return [strtotime('today 00:00'), time() + 1];
}

/** İstifadəçi üzrə gündəlik hesabat məlumatı. */
function report_data(PDO $pdo, int $start, int $end): array
{
    $out = [];
    foreach ($pdo->query('SELECT name FROM users ORDER BY name')->fetchAll(PDO::FETCH_COLUMN) as $u) {
        $out[$u] = ['user' => $u, 'events' => 0, 'prompts' => 0, 'edits' => 0, 'first' => 0, 'last' => 0, 'projects' => [],
            'done' => [], 'review' => 0, 'doing' => 0, 'todo' => 0, 'cmd_done' => 0, 'cmd_failed' => 0];
    }
    $in = "'" . implode("','", EDIT_TOOLS) . "'";
    $q = $pdo->prepare("SELECT user, COUNT(*) AS n, MIN(created_at) AS f, MAX(created_at) AS l,
            SUM(CASE WHEN tool IN ($in) THEN 1 ELSE 0 END) AS edits,
            SUM(CASE WHEN event = 'UserPromptSubmit' THEN 1 ELSE 0 END) AS prompts
        FROM events WHERE created_at >= ? AND created_at < ? GROUP BY user");
    $q->execute([$start, $end]);
    foreach ($q->fetchAll() as $r) {
        if (isset($out[$r['user']])) {
            $out[$r['user']] = array_merge($out[$r['user']], ['events' => (int)$r['n'], 'first' => (int)$r['f'], 'last' => (int)$r['l'], 'edits' => (int)$r['edits'], 'prompts' => (int)$r['prompts']]);
        }
    }
    $q = $pdo->prepare('SELECT DISTINCT user, project FROM events WHERE created_at >= ? AND created_at < ?');
    $q->execute([$start, $end]);
    foreach ($q->fetchAll() as $r) {
        if (isset($out[$r['user']])) {
            $out[$r['user']]['projects'][] = $r['project'];
        }
    }
    $q = $pdo->prepare("SELECT assignee, title FROM tasks WHERE status = 'done' AND done_at >= ? AND done_at < ?");
    $q->execute([$start, $end]);
    foreach ($q->fetchAll() as $r) {
        if (isset($out[$r['assignee']])) {
            $out[$r['assignee']]['done'][] = $r['title'];
        }
    }
    foreach ($pdo->query("SELECT assignee, status, COUNT(*) AS n FROM tasks WHERE status IN ('todo','doing','review') GROUP BY assignee, status")->fetchAll() as $r) {
        if (isset($out[$r['assignee']])) {
            $out[$r['assignee']][$r['status']] = (int)$r['n'];
        }
    }
    $q = $pdo->prepare('SELECT user, status, COUNT(*) AS n FROM commands WHERE created_at >= ? AND created_at < ? GROUP BY user, status');
    $q->execute([$start, $end]);
    foreach ($q->fetchAll() as $r) {
        if (isset($out[$r['user']])) {
            if ($r['status'] === 'done') {
                $out[$r['user']]['cmd_done'] = (int)$r['n'];
            } elseif ($r['status'] === 'failed') {
                $out[$r['user']]['cmd_failed'] = (int)$r['n'];
            }
        }
    }
    return array_values($out);
}

function report_text(array $rows, string $title): string
{
    $lines = ['📊 ' . $title, ''];
    $any = false;
    foreach ($rows as $r) {
        $active = $r['events'] > 0 || $r['done'] || $r['cmd_done'];
        $any = $any || $active;
        if (!$active && !$r['todo'] && !$r['doing'] && !$r['review']) {
            continue;
        }
        $l = '👤 ' . $r['user'];
        if ($active) {
            $l .= ': ' . count($r['projects']) . ' proyekt (' . implode(', ', array_slice($r['projects'], 0, 5)) . '), '
                . $r['edits'] . ' fayl dəyişikliyi, ' . $r['prompts'] . ' prompt'
                . ($r['first'] ? ', ' . date('H:i', $r['first']) . '–' . date('H:i', $r['last']) : '');
        } else {
            $l .= ': fəaliyyət yoxdur';
        }
        $lines[] = $l;
        foreach (array_slice($r['done'], 0, 6) as $t) {
            $lines[] = '   ✅ ' . $t;
        }
        $open = [];
        if ($r['doing']) {
            $open[] = $r['doing'] . ' işləyir';
        }
        if ($r['review']) {
            $open[] = $r['review'] . ' yoxlamada';
        }
        if ($r['todo']) {
            $open[] = $r['todo'] . ' gözləyir';
        }
        if ($open) {
            $lines[] = '   📌 ' . implode(', ', $open);
        }
    }
    if (!$any) {
        $lines[] = 'Bu dövr üçün fəaliyyət qeydə alınmayıb.';
    }
    return implode("\n", $lines);
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- Jarvis yaddaşı: istifadəçi haqqında qısa qeydlər (jarvis.php, jarvis_modules/memory.php) ---------- */
const MEMORY_MAX = 40;
function memory_table(PDO $pdo): void
{
    static $done = false;
    if (!$done) {
        $done = true;
        $pdo->exec("CREATE TABLE IF NOT EXISTS jarvis_memory (
            user VARCHAR(64) NOT NULL,
            id VARCHAR(16) NOT NULL,
            note VARCHAR(400) NOT NULL,
            created_at INT NOT NULL,
            PRIMARY KEY (user, id)
        )");
    }
}
function memory_all(PDO $pdo, string $user): array
{
    memory_table($pdo);
    $st = $pdo->prepare('SELECT id, note, created_at FROM jarvis_memory WHERE user = ? ORDER BY created_at DESC LIMIT ' . MEMORY_MAX);
    $st->execute([$user]);
    return $st->fetchAll();
}
