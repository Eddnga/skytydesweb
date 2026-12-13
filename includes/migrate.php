<?php
declare(strict_types=1);

const DB_VERSION = 12;

/** Tables added in version 2 (offers, hosts, newsletter). */
function schema_v2(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS offers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            tag VARCHAR(80) NULL,
            summary TEXT NULL,
            terms TEXT NULL,
            image VARCHAR(255) NULL,
            tour_id INT UNSIGNED NULL,
            valid_from DATETIME NULL,
            valid_until DATETIME NULL,
            sort INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS team (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            role VARCHAR(120) NULL,
            bio TEXT NULL,
            image VARCHAR(255) NULL,
            sort INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS subscribers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL UNIQUE,
            name VARCHAR(120) NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

/** Version 3: documents library (company profile, rates, brochures). */
function schema_v3(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS documents (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            category VARCHAR(80) NULL,
            summary TEXT NULL,
            file VARCHAR(255) NULL,
            file_size INT UNSIGNED NULL,
            image VARCHAR(255) NULL,
            access VARCHAR(12) NOT NULL DEFAULT 'public',
            featured TINYINT(1) NOT NULL DEFAULT 0,
            downloads INT UNSIGNED NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

/** Version 4: where a review came from (website, Google, TripAdvisor, Facebook). */
function add_review_source_columns(): void
{
    foreach (["ALTER TABLE reviews ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'website'", "ALTER TABLE reviews ADD COLUMN source_url VARCHAR(255) NULL"] as $sql) {
        try {
            db()->exec($sql);
        } catch (Throwable $e) {
            // column already exists
        }
    }
}

/** Version 5: super admin, visitor insights, fuller audit trail, custom sections. */
function schema_v5(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS page_views (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            path VARCHAR(255) NOT NULL,
            title VARCHAR(160) NULL,
            ip VARCHAR(45) NULL,
            visitor CHAR(16) NULL,
            referrer VARCHAR(120) NULL,
            device VARCHAR(12) NULL,
            browser VARCHAR(20) NULL,
            ms INT UNSIGNED NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE INDEX idx_views_time ON page_views (created_at)",
        "CREATE TABLE IF NOT EXISTS ip_geo (
            ip VARCHAR(45) NOT NULL PRIMARY KEY,
            country VARCHAR(80) NULL,
            country_code CHAR(2) NULL,
            region VARCHAR(80) NULL,
            city VARCHAR(80) NULL,
            org VARCHAR(120) NULL,
            looked_up_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS custom_types (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(40) NOT NULL UNIQUE,
            label VARCHAR(80) NOT NULL,
            one_label VARCHAR(80) NOT NULL,
            intro TEXT NULL,
            fields MEDIUMTEXT NOT NULL,
            in_menu TINYINT(1) NOT NULL DEFAULT 0,
            public TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}
function upgrade_v5(): void
{
    global $CONFIG;
    $sqlite = ($CONFIG['db']['driver'] ?? 'mysql') === 'sqlite';
    foreach (schema_v5() as $sql) {
        try {
            db()->exec($sqlite ? to_sqlite($sql) : $sql);
        } catch (Throwable $e) {
            // index already exists
        }
    }
    try {
        db()->exec('ALTER TABLE audit_log ADD COLUMN details TEXT NULL');
    } catch (Throwable $e) {
        // column already exists
    }
    // the first administrator becomes the super admin
    if (!(int) val("SELECT COUNT(*) FROM users WHERE role = 'superadmin'")) {
        $first = val("SELECT id FROM users WHERE role = 'admin' AND active = 1 ORDER BY id LIMIT 1");
        if ($first) q("UPDATE users SET role = 'superadmin' WHERE id = ?", [(int) $first]);
    }
}

/** Version 6: optional search-engine title & description on tours, destinations and blog posts. */
function upgrade_v6(): void
{
    foreach (['tours', 'destinations', 'posts'] as $t) {
        foreach (["ALTER TABLE $t ADD COLUMN seo_title VARCHAR(255) NULL", "ALTER TABLE $t ADD COLUMN seo_description TEXT NULL"] as $sql) {
            try {
                db()->exec($sql);
            } catch (Throwable $e) {
                // column already exists
            }
        }
    }
}

/** Version 7: email log and "welcome email sent" on subscribers. */
function upgrade_v7(): void
{
    global $CONFIG;
    $sql = "CREATE TABLE IF NOT EXISTS email_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        to_email VARCHAR(190) NOT NULL,
        subject VARCHAR(200) NOT NULL,
        template VARCHAR(40) NULL,
        status VARCHAR(10) NOT NULL,
        error VARCHAR(300) NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    try {
        db()->exec(($CONFIG['db']['driver'] ?? 'mysql') === 'sqlite' ? to_sqlite($sql) : $sql);
    } catch (Throwable $e) {
    }
    try {
        db()->exec('ALTER TABLE subscribers ADD COLUMN welcomed_at DATETIME NULL');
    } catch (Throwable $e) {
    }
}

/** Version 8: email address on WhatsApp leads. */
function upgrade_v8(): void
{
    try {
        db()->exec('ALTER TABLE leads ADD COLUMN email VARCHAR(190) NULL');
    } catch (Throwable $e) {
    }
}

/** Version 9: bookings, price list, quotations, invoices, payments and vouchers. */
function schema_v9(): array
{
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $money = 'DECIMAL(12,2) NULL';
    return [
        "CREATE TABLE IF NOT EXISTS clients (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, email VARCHAR(190) NULL, phone VARCHAR(40) NULL,
            country VARCHAR(80) NULL, residency VARCHAR(20) NOT NULL DEFAULT 'non_resident', company VARCHAR(160) NULL, kra_pin VARCHAR(20) NULL, address TEXT NULL, notes TEXT NULL,
            created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS hotels (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, destination_id INT UNSIGNED NULL, kind VARCHAR(30) NULL,
            meal_plan VARCHAR(60) NULL, email VARCHAR(190) NULL, phone VARCHAR(40) NULL, contact VARCHAR(120) NULL, notes TEXT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS hotel_rates (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, hotel_id INT UNSIGNED NOT NULL, label VARCHAR(60) NOT NULL,
            date_from DATE NOT NULL, date_to DATE NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'USD', meal_plan VARCHAR(60) NULL,
            res_pps $money, res_single $money, res_child $money, nr_pps $money, nr_single $money, nr_child $money) $t",
        "CREATE TABLE IF NOT EXISTS transport (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, kind VARCHAR(30) NULL, capacity INT NULL,
            unit VARCHAR(30) NOT NULL DEFAULT 'day', currency CHAR(3) NOT NULL DEFAULT 'KES', rate $money, provider VARCHAR(160) NULL, email VARCHAR(190) NULL,
            phone VARCHAR(40) NULL, notes TEXT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS extras (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL, destination_id INT UNSIGNED NULL, category VARCHAR(40) NULL,
            unit VARCHAR(30) NOT NULL DEFAULT 'person_day', currency CHAR(3) NOT NULL DEFAULT 'USD', res_adult $money, res_child $money, nr_adult $money, nr_child $money,
            notes TEXT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS bookings (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ref VARCHAR(30) NOT NULL UNIQUE, client_id INT UNSIGNED NULL, lead_id INT UNSIGNED NULL,
            title VARCHAR(200) NOT NULL, start_date DATE NULL, end_date DATE NULL, adults INT NOT NULL DEFAULT 2, children INT NOT NULL DEFAULT 0,
            residency VARCHAR(20) NOT NULL DEFAULT 'non_resident', guests TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'enquiry', notes TEXT NULL,
            created_by INT UNSIGNED NULL, created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS billing_docs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(10) NOT NULL, number VARCHAR(30) NOT NULL UNIQUE,
            booking_id INT UNSIGNED NOT NULL, source_id INT UNSIGNED NULL, currency CHAR(3) NOT NULL DEFAULT 'KES', issue_date DATE NULL, due_date DATE NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft', markup DECIMAL(6,2) NOT NULL DEFAULT 0, discount $money, vat_mode VARCHAR(10) NOT NULL DEFAULT 'none',
            vat_rate DECIMAL(5,2) NOT NULL DEFAULT 16, deposit_pct DECIMAL(5,2) NULL, subtotal $money, vat $money, total $money, cost $money,
            etims_no VARCHAR(60) NULL, notes TEXT NULL, terms TEXT NULL, sent_at DATETIME NULL, accepted_at DATETIME NULL, created_by INT UNSIGNED NULL,
            created_at DATETIME NULL, updated_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS billing_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, doc_id INT UNSIGNED NOT NULL, sort INT NOT NULL DEFAULT 0,
            kind VARCHAR(20) NOT NULL DEFAULT 'custom', ref_id INT UNSIGNED NULL, description VARCHAR(255) NOT NULL, detail TEXT NULL,
            date_from DATE NULL, date_to DATE NULL, qty DECIMAL(10,2) NOT NULL DEFAULT 1, unit_price $money, total $money, cost $money) $t",
        "CREATE TABLE IF NOT EXISTS payments (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, doc_id INT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL, currency CHAR(3) NOT NULL,
            method VARCHAR(30) NOT NULL, reference VARCHAR(80) NULL, paid_on DATE NOT NULL, note VARCHAR(255) NULL, receipt_no VARCHAR(30) NULL,
            created_by INT UNSIGNED NULL, created_at DATETIME NULL) $t",
        "CREATE TABLE IF NOT EXISTS vouchers (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, number VARCHAR(30) NOT NULL UNIQUE, booking_id INT UNSIGNED NOT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'supplier', supplier_kind VARCHAR(20) NULL, supplier_id INT UNSIGNED NULL, supplier_name VARCHAR(160) NULL,
            supplier_contact VARCHAR(255) NULL, date_from DATE NULL, date_to DATE NULL, services TEXT NULL, notes TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued',
            created_by INT UNSIGNED NULL, created_at DATETIME NULL, updated_at DATETIME NULL) $t",
    ];
}
function upgrade_v9(): void
{
    global $CONFIG;
    $sqlite = ($CONFIG['db']['driver'] ?? 'mysql') === 'sqlite';
    foreach (schema_v9() as $sql) {
        try {
            db()->exec($sqlite ? to_sqlite($sql) : $sql);
        } catch (Throwable $e) {
            error_log('v9: ' . $e->getMessage());
        }
    }
    try {
        db()->exec('ALTER TABLE leads ADD COLUMN booking_id INT NULL');
    } catch (Throwable $e) {
    }
}

function to_sqlite(string $sql): string
{
    $sql = preg_replace('/INT UNSIGNED AUTO_INCREMENT PRIMARY KEY/', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
    $sql = preg_replace('/\)\s*ENGINE=.*$/s', ')', $sql);
    $sql = str_replace(['MEDIUMTEXT', 'TINYINT(1)', 'TINYINT', 'INT UNSIGNED'], ['TEXT', 'INTEGER', 'INTEGER', 'INTEGER'], $sql);
    $sql = preg_replace('/CREATE INDEX (\w+)/', 'CREATE INDEX IF NOT EXISTS $1', $sql);
    return $sql;
}

/** Brings an existing database up to date (runs once, after you upload a new version). */
function maybe_migrate(): void
{
    global $CONFIG;
    if (!is_file(ROOT . '/config.php')) return;
    try {
        $v = (int) (settings()['db_version'] ?? 1);
        if ($v >= DB_VERSION) return;
        $sqlite = ($CONFIG['db']['driver'] ?? 'mysql') === 'sqlite';
        if ($v < 2) {
            foreach (schema_v2() as $sql) db()->exec($sqlite ? to_sqlite($sql) : $sql);
            seed_v2_defaults();
        }
        if ($v < 3) foreach (schema_v3() as $sql) db()->exec($sqlite ? to_sqlite($sql) : $sql);
        if ($v < 4) add_review_source_columns();
        if ($v < 5) upgrade_v5();
        if ($v < 6) upgrade_v6();
        if ($v < 7) upgrade_v7();
        if ($v < 8) upgrade_v8();
        if ($v < 9) upgrade_v9();
        if ($v < 10) upgrade_v10();
        if ($v < 11) upgrade_v11();
        if ($v < 12) upgrade_v12();
        set_setting('db_version', (string) DB_VERSION);
    } catch (Throwable $e) {
        error_log('migration failed: ' . $e->getMessage());
    }
}

/** Starter values for the new sections (only filled if empty). */
function seed_v2_defaults(): void
{
    $defaults = [
        'ways' => "Group departures|Join a small group on set dates — the easiest way to safari on a budget.|tours.php\nPrivate safaris|Your own vehicle and guide, on your dates, at your pace.|tours.php\nTailor-made journeys|Tell us your dream trip and we'll design it from scratch.|contact.php",
        'credentials' => '',
        'impact_title' => 'Travel that gives *back*',
        'impact_body' => "We work with local guides, drivers and community-run experiences, and we follow park rules that keep wildlife wild. Every trip is planned to leave the places we love better than we found them.",
        'newsletter_title' => 'Join the SkyTydes *family*',
        'newsletter_body' => 'Special offers, travel tips and new trips — a few times a month, never spam.',
        'offers_intro' => 'Limited-time deals on our favourite trips. Offers depend on your travel dates — message us on WhatsApp to check availability.',
    ];
    foreach ($defaults as $k => $v) if (setting($k) === '' && !array_key_exists($k, settings())) set_setting($k, $v);
    if (!(int) val('SELECT COUNT(*) FROM team')) {
        insert('team', ['name' => 'Samuel Mwangi', 'role' => 'Director', 'bio' => null, 'sort' => 0, 'active' => 1]);
        insert('team', ['name' => 'Susan Muthoni', 'role' => 'Director', 'bio' => null, 'sort' => 1, 'active' => 1]);
    }
    if (!(int) val('SELECT COUNT(*) FROM offers')) {
        $tid = val('SELECT id FROM tours ORDER BY id LIMIT 1');
        insert('offers', ['title' => '[Example] Kids travel free', 'tag' => 'Kids stay free', 'summary' => 'Children under 12 sharing with two adults travel free on selected dates. Edit or delete this example before publishing.', 'terms' => "Valid for children under 12 sharing a room with two paying adults.\nSubject to availability on your travel dates.", 'image' => 'seed/amboseli.jpg', 'tour_id' => $tid ?: null, 'valid_until' => date('Y-m-d 23:59:59', strtotime('+3 months')), 'sort' => 0, 'active' => 0]);
        insert('offers', ['title' => '[Example] Book early, save more', 'tag' => '10% off', 'summary' => 'Confirm your migration safari early and save. Edit or delete this example before publishing.', 'terms' => "Deposit required within 7 days of confirmation.\nNot combinable with other offers.", 'image' => 'seed/mara.jpg', 'tour_id' => null, 'valid_until' => date('Y-m-d 23:59:59', strtotime('+2 months')), 'sort' => 1, 'active' => 0]);
    }
}

/** Version 10: email invites, password reset links, "change password at next login". */
function upgrade_v10(): void
{
    foreach ([
        'must_change_pw TINYINT NOT NULL DEFAULT 0',
        'pw_changed_at DATETIME NULL',
        'token_hash VARCHAR(64) NULL',
        'token_kind VARCHAR(10) NULL',
        'token_expires DATETIME NULL',
        'invited_at DATETIME NULL',
    ] as $col) {
        try { db()->exec('ALTER TABLE users ADD COLUMN ' . $col); } catch (Throwable $e) { /* already there */ }
    }
}

/** Version 11: the 0723 number is retired — everything uses +254 713 716 986. */
function upgrade_v11(): void
{
    $new = '+254 713 716 986';
    foreach (rows('SELECT k, v FROM settings') as $r) {
        $v = (string) $r['v'];
        if (!preg_match('/723\D{0,3}022\D{0,3}702/', $v)) continue;
        $o = $v;
        if ($r['k'] === 'whatsapp') $v = '254713716986';
        elseif ($r['k'] === 'phone2') $v = '';
        else {
            // drop whole lines / list entries that only carried the old number
            $v = preg_replace('/^[^\n]*\|\s*\+?254\s?723\s?022\s?702[^\n]*\n?/mu', '', $v);
            $v = preg_replace('/\s*[·|,]\s*\+?254\s?723\s?022\s?702/u', '', $v);
            $v = preg_replace('/\+?254\s?723\s?022\s?702\s*[·|,]\s*/u', '', $v);
            $v = preg_replace('/\+?254\s?723\s?022\s?702|0723\s?022\s?702/', $new, $v);
            $v = trim($v) === '' ? $new : $v;
        }
        if ($v !== $o) set_setting($r['k'], $v);
    }
    // the second phone was the one that's now the only number
    if (setting('phone1') === setting('phone2')) set_setting('phone2', '');
}

/** Version 12: confirmed (double opt-in) subscribers, bot checks, newsletters. */
function upgrade_v12(): void
{
    foreach ([
        "status VARCHAR(12) NOT NULL DEFAULT 'pending'",
        'confirmed_at DATETIME NULL',
        'confirm_sent_at DATETIME NULL',
        'welcomed_at DATETIME NULL',
        'secs SMALLINT NULL',          // seconds between page load and sign-up (bots are instant)
        'source VARCHAR(20) NULL',
    ] as $col) {
        try { db()->exec('ALTER TABLE subscribers ADD COLUMN ' . $col); } catch (Throwable $e) { /* already there */ }
    }
    $sqlite = ($GLOBALS['CONFIG']['db']['driver'] ?? 'mysql') === 'sqlite';
    $auto = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    db()->exec("CREATE TABLE IF NOT EXISTS campaigns (
        id $auto,
        subject VARCHAR(200) NOT NULL,
        preheader VARCHAR(200) NULL,
        heading VARCHAR(200) NULL,
        body TEXT NULL,
        image VARCHAR(255) NULL,
        button_label VARCHAR(80) NULL,
        button_url VARCHAR(500) NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'draft',
        total INT NOT NULL DEFAULT 0,
        sent INT NOT NULL DEFAULT 0,
        failed INT NOT NULL DEFAULT 0,
        created_by INT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NULL,
        started_at DATETIME NULL,
        finished_at DATETIME NULL
    )$tail");
    db()->exec("CREATE TABLE IF NOT EXISTS campaign_sends (
        id $auto,
        campaign_id INT NOT NULL,
        email VARCHAR(190) NOT NULL,
        name VARCHAR(120) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'queued',
        error VARCHAR(255) NULL,
        sent_at DATETIME NULL
    )$tail");
    try { db()->exec('CREATE UNIQUE INDEX campaign_sends_uniq ON campaign_sends (campaign_id, email)'); } catch (Throwable $e) {}
    try { db()->exec('CREATE INDEX campaign_sends_q ON campaign_sends (campaign_id, status)'); } catch (Throwable $e) {}
    // Everyone who joined before double opt-in existed has never confirmed: they start as "pending".
    // The admin can delete the likely bots and confirm (or ask to confirm) the rest.
    try { db()->exec("UPDATE subscribers SET status = 'pending' WHERE status IS NULL OR status = ''"); } catch (Throwable $e) {}
    // marked "legacy" so they don't expire by themselves: the admin decides (remove bots / ask to confirm)
    try { db()->exec("UPDATE subscribers SET source = 'legacy' WHERE source IS NULL"); } catch (Throwable $e) {}
}
