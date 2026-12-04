<?php
// One-time move of the old forms (MySQL tables + CSV fallback + data/cv) into the admin's data files.
// Runs from admin/index.php until it succeeds once; afterwards data/config.json has legacy_imported set.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store.php';

function legacy_db(): ?PDO {
    if (!defined('DB_HOST') || DB_HOST === '') return null;
    return new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]);
}

function legacy_rows(?PDO $pdo, string $table): array {
    $rows = [];
    if ($pdo) {
        try { $rows = $pdo->query("SELECT * FROM `$table` ORDER BY id")->fetchAll(); }
        catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; } // table never created = nothing to move
    }
    $file = DATA_DIR . "/$table.csv";
    if (is_file($file) && ($fh = fopen($file, 'r'))) {
        $head = fgetcsv($fh);
        while ($head && ($r = fgetcsv($fh)) !== false) if (count($r) === count($head)) $rows[] = array_combine($head, $r);
        fclose($fh);
    }
    return $rows;
}

/** True once everything is copied. Throws (and is retried on the next admin visit) if the database cannot be read. */
function import_legacy_entries(): bool {
    // Old forms fell back to CSV whenever MySQL refused them, so a database we cannot reach holds nothing to move.
    try { $pdo = legacy_db(); } catch (PDOException $e) { error_log('Legacy import: no database, CSV only: ' . $e->getMessage()); $pdo = null; }
    $msgs = $apps = [];
    foreach (legacy_rows($pdo, 'enquiries') as $r) {
        $msgs[] = ['name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'],
                   'subject' => trim($r['service'] . ($r['company'] !== '' ? ' (' . $r['company'] . ')' : '')),
                   'message' => (string)$r['message'], 'id' => new_id(), 'created' => strtotime($r['created_at']), 'status' => 'new'];
    }
    foreach (legacy_rows($pdo, 'applications') as $r) {
        $cv = DATA_DIR . '/cv/' . basename((string)$r['cv_file']);
        $type = is_file($cv) ? resume_type($cv) : '';
        if (!$type) continue; // an application without its CV file cannot be opened in the admin
        if (!is_dir(RESUME_DIR)) mkdir(RESUME_DIR, 0755, true);
        $stored = new_id() . '.' . $type;
        if (!copy($cv, RESUME_DIR . '/' . $stored)) continue;
        $apps[] = ['name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'], 'position' => $r['position'],
                   'experience' => $r['experience'], 'location' => $r['city'], 'message' => (string)$r['message'],
                   'id' => new_id(), 'file' => $stored, 'file_name' => preg_replace('/[^A-Za-z0-9._-]+/', '_', $r['name']) . '-CV.' . $type,
                   'created' => strtotime($r['created_at']), 'status' => 'new'];
    }
    $byDate = fn($a, $b) => $b['created'] - $a['created'];
    if ($msgs) store('messages', function ($d) use ($msgs, $byDate) { $d = array_merge($d, $msgs); usort($d, $byDate); return $d; });
    if ($apps) store('applications', function ($d) use ($apps, $byDate) { $d = array_merge($d, $apps); usort($d, $byDate); return $d; });
    return true;
}
