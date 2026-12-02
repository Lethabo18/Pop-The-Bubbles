<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Lax',
]);
session_start();

function respond(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        respond(400, ['error' => 'A valid JSON request body is required.']);
    }

    return $body;
}

function requireUserId(): int
{
    if (!isset($_SESSION['user_id'])) {
        respond(401, ['error' => 'Please sign in to continue.']);
    }

    return (int) $_SESSION['user_id'];
}

function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
{
    $statement = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
    if (!$statement->fetch()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function schemaIsReady(PDO $pdo): bool
{
    try {
        $statement = $pdo->query('SELECT MAX(version) FROM schema_migrations');
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) === '42S02') {
            return false;
        }
        throw $error;
    }

    return (int) $statement->fetchColumn() >= 2;
}

function getDatabase(): PDO
{
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $name = getenv('DB_NAME') ?: 'pop_bubbles';
    $user = getenv('DB_USER') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';
    $pdo = new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3,
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    if (schemaIsReady($pdo)) {
        return $pdo;
    }

    $lock = $pdo->query("SELECT GET_LOCK('pop_bubbles_schema_migration', 30)")->fetchColumn();
    if ((int) $lock !== 1) {
        throw new RuntimeException('Could not acquire the database schema migration lock.');
    }

    try {
        if (schemaIsReady($pdo)) {
            return $pdo;
        }

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(24) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                best_score INT UNSIGNED NOT NULL DEFAULT 0,
                email VARCHAR(254) NULL,
                display_name VARCHAR(80) NULL,
                bio TEXT NULL,
                avatar_mime VARCHAR(32) NULL,
                avatar_data MEDIUMBLOB NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        ensureColumn($pdo, 'users', 'email', 'VARCHAR(254) NULL');
        ensureColumn($pdo, 'users', 'display_name', 'VARCHAR(80) NULL');
        ensureColumn($pdo, 'users', 'bio', 'TEXT NULL');
        ensureColumn($pdo, 'users', 'avatar_mime', 'VARCHAR(32) NULL');
        ensureColumn($pdo, 'users', 'avatar_data', 'MEDIUMBLOB NULL');
        $emailIndex = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'users_email_unique'");
        if (!$emailIndex->fetch()) {
            $pdo->exec('CREATE UNIQUE INDEX users_email_unique ON users (email)');
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS game_progress (
                user_id INT UNSIGNED NOT NULL PRIMARY KEY,
                score INT UNSIGNED NOT NULL DEFAULT 0,
                elapsed_seconds DECIMAL(5,1) NOT NULL DEFAULT 0,
                run_id CHAR(36) NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_game_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        ensureColumn($pdo, 'game_progress', 'run_id', 'CHAR(36) NULL');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS game_runs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                run_id CHAR(36) NOT NULL UNIQUE,
                game_slug VARCHAR(80) NOT NULL,
                game_name VARCHAR(100) NOT NULL,
                score INT UNSIGNED NOT NULL,
                completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX game_runs_user_date (user_id, completed_at),
                CONSTRAINT fk_game_runs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS password_resets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL UNIQUE,
                token_hash CHAR(64) NOT NULL UNIQUE,
                created_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                consumed_at DATETIME NULL,
                CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (1), (2)');
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('pop_bubbles_schema_migration')");
    }

    return $pdo;
}

function getPasswordResetMailConfiguration(): array
{
    $from = trim((string) getenv('MAIL_FROM'));
    $baseUrl = trim((string) getenv('APP_BASE_URL'));
    $baseUrlParts = parse_url($baseUrl);
    if (
        !filter_var($from, FILTER_VALIDATE_EMAIL)
        || !$baseUrlParts
        || !in_array($baseUrlParts['scheme'] ?? '', ['http', 'https'], true)
        || empty($baseUrlParts['host'])
        || isset($baseUrlParts['user'])
        || isset($baseUrlParts['pass'])
        || isset($baseUrlParts['query'])
        || isset($baseUrlParts['fragment'])
        || preg_match('/[\r\n]/', $from)
    ) {
        respond(503, [
            'error' => 'Password reset email is not configured. Set MAIL_FROM and APP_BASE_URL, then configure SMTP in XAMPP.',
        ]);
    }

    return ['from' => $from, 'baseUrl' => rtrim($baseUrl, '/')];
}

function sendPasswordResetEmail(string $recipient, string $token, array $mailConfiguration): bool
{
    $resetUrl = $mailConfiguration['baseUrl'] . '/index.html?reset_token=' . rawurlencode($token);
    $message = implode("\r\n", [
        "We received a request to reset the password for your Lethabo's Arcade account.",
        '',
        'Choose a new password using this one-time link:',
        $resetUrl,
        '',
        'This link expires in 30 minutes. If you did not request a reset, you can ignore this email.',
    ]);
    $headers = implode("\r\n", [
        "From: Lethabo's Arcade <{$mailConfiguration['from']}>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: PHP/' . PHP_VERSION,
    ]);

    return mail($recipient, "Reset your Lethabo's Arcade password", $message, $headers);
}

try {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $requestOrigin = ($isHttps ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
        if (!hash_equals($requestOrigin, $origin)) {
            respond(403, ['error' => 'Cross-origin requests are not allowed.']);
        }
    }

    $pdo = getDatabase();
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'session' && $method === 'GET') {
        if (!isset($_SESSION['user_id'])) {
            respond(200, ['user' => null]);
        }

        $statement = $pdo->prepare('SELECT username, best_score, email, display_name, bio, avatar_mime FROM users WHERE id = ?');
        $statement->execute([(int) $_SESSION['user_id']]);
        $user = $statement->fetch();
        if (!$user) {
            $_SESSION = [];
            session_destroy();
            respond(200, ['user' => null]);
        }

        respond(200, [
            'user' => [
                'username' => $user['username'],
                'bestScore' => (int) $user['best_score'],
                'displayName' => $user['display_name'] ?: $user['username'],
                'hasAvatar' => $user['avatar_mime'] !== null,
            ],
        ]);
    }

    if ($action === 'signup' && $method === 'POST') {
        $body = readJsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $displayName = trim((string) ($body['displayName'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_]{3,24}$/', $username)) {
            respond(400, ['error' => 'Username must be 3–24 letters, numbers, or underscores.']);
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            respond(400, ['error' => 'Password must be at least 8 and no more than 72 bytes.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            respond(400, ['error' => 'Enter a valid email address.']);
        }
        if (strlen($displayName) < 1 || strlen($displayName) > 80) {
            respond(400, ['error' => 'Display name must be 1–80 characters.']);
        }

        try {
            $statement = $pdo->prepare('INSERT INTO users (username, password_hash, email, display_name) VALUES (?, ?, ?, ?)');
            $statement->execute([$username, password_hash($password, PASSWORD_DEFAULT), $email, $displayName]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                respond(409, ['error' => 'That username or email address is already in use.']);
            }
            throw $error;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $pdo->lastInsertId();
        respond(201, [
            'user' => [
                'username' => $username,
                'bestScore' => 0,
                'displayName' => $displayName,
                'hasAvatar' => false,
            ],
        ]);
    }

    if ($action === 'signin' && $method === 'POST') {
        $body = readJsonBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $statement = $pdo->prepare('SELECT id, username, password_hash, best_score FROM users WHERE username = ?');
        $statement->execute([$username]);
        $user = $statement->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            respond(401, ['error' => 'Username or password is incorrect.']);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        respond(200, [
            'user' => [
                'username' => $user['username'],
                'bestScore' => (int) $user['best_score'],
            ],
        ]);
    }

    if ($action === 'request_password_reset' && $method === 'POST') {
        $body = readJsonBody();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            respond(400, ['error' => 'Enter a valid email address.']);
        }
        $mailConfiguration = getPasswordResetMailConfiguration();

        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT id FROM users WHERE email = ? FOR UPDATE');
        $statement->execute([$email]);
        $userId = $statement->fetchColumn();
        if ($userId === false) {
            $pdo->commit();
            respond(200, ['message' => 'If an account uses that email, a password reset link will be sent.']);
        }

        $statement = $pdo->prepare(
            'SELECT id FROM password_resets
             WHERE user_id = ? AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
             FOR UPDATE'
        );
        $statement->execute([(int) $userId]);
        if ($statement->fetch()) {
            $pdo->commit();
            respond(200, ['message' => 'If an account uses that email, a password reset link will be sent.']);
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $statement = $pdo->prepare(
            'INSERT INTO password_resets (user_id, token_hash, created_at, expires_at, consumed_at)
             VALUES (?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE), NULL)
             ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), created_at = VALUES(created_at),
                 expires_at = VALUES(expires_at), consumed_at = NULL'
        );
        $statement->execute([(int) $userId, $tokenHash]);
        $pdo->commit();

        if (!sendPasswordResetEmail($email, $token, $mailConfiguration)) {
            $statement = $pdo->prepare(
                'UPDATE password_resets SET consumed_at = UTC_TIMESTAMP()
                 WHERE user_id = ? AND token_hash = ?'
            );
            $statement->execute([(int) $userId, $tokenHash]);
            error_log('Password reset email delivery failed. Check XAMPP SMTP configuration.');
            respond(503, ['error' => 'The reset email could not be sent. Check XAMPP SMTP settings and try again.']);
        }

        respond(200, ['message' => 'If an account uses that email, a password reset link will be sent.']);
    }

    if ($action === 'reset_password' && $method === 'POST') {
        $body = readJsonBody();
        $token = (string) ($body['token'] ?? '');
        $password = (string) ($body['password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            respond(400, ['error' => 'This reset link is invalid or has expired. Request a new one.']);
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            respond(400, ['error' => 'Password must be at least 8 and no more than 72 bytes.']);
        }

        $pdo->beginTransaction();
        $statement = $pdo->prepare(
            'SELECT user_id FROM password_resets
             WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()
             FOR UPDATE'
        );
        $statement->execute([hash('sha256', $token)]);
        $userId = $statement->fetchColumn();
        if ($userId === false) {
            $pdo->commit();
            respond(400, ['error' => 'This reset link is invalid or has expired. Request a new one.']);
        }

        $statement = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $statement->execute([password_hash($password, PASSWORD_DEFAULT), (int) $userId]);
        $statement = $pdo->prepare(
            'UPDATE password_resets SET consumed_at = UTC_TIMESTAMP()
             WHERE user_id = ? AND consumed_at IS NULL'
        );
        $statement->execute([(int) $userId]);
        $pdo->commit();
        respond(200, ['message' => 'Your password has been changed. You can now sign in.']);
    }

    if ($action === 'signout' && $method === 'POST') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $cookie['path'],
                'domain' => $cookie['domain'],
                'secure' => $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $cookie['samesite'],
            ]);
        }
        session_destroy();
        respond(200, ['ok' => true]);
    }

    if ($action === 'profile' && $method === 'GET') {
        $userId = requireUserId();
        $statement = $pdo->prepare(
            'SELECT username, email, display_name, bio, best_score, avatar_mime, created_at
             FROM users WHERE id = ?'
        );
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            respond(404, ['error' => 'Profile not found.']);
        }

        $statement = $pdo->prepare('SELECT COUNT(*) FROM game_runs WHERE user_id = ?');
        $statement->execute([$userId]);
        $totalRuns = (int) $statement->fetchColumn();
        $statement = $pdo->prepare(
            'SELECT game_name AS gameName, score, completed_at AS completedAt
             FROM game_runs WHERE user_id = ? ORDER BY completed_at DESC, id DESC'
        );
        $statement->execute([$userId]);
        respond(200, [
            'profile' => [
                'username' => $user['username'],
                'email' => $user['email'],
                'displayName' => $user['display_name'] ?: $user['username'],
                'bio' => $user['bio'] ?? '',
                'bestScore' => (int) $user['best_score'],
                'totalRuns' => $totalRuns,
                'hasAvatar' => $user['avatar_mime'] !== null,
                'createdAt' => $user['created_at'],
                'runs' => $statement->fetchAll(),
            ],
        ]);
    }

    if ($action === 'profile' && $method === 'PUT') {
        $userId = requireUserId();
        $body = readJsonBody();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $displayName = trim((string) ($body['displayName'] ?? ''));
        $bio = trim((string) ($body['bio'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            respond(400, ['error' => 'Enter a valid email address.']);
        }
        if (strlen($displayName) < 1 || strlen($displayName) > 80) {
            respond(400, ['error' => 'Display name must be 1–80 characters.']);
        }
        if (strlen($bio) > 500) {
            respond(400, ['error' => 'Bio must be 500 characters or fewer.']);
        }

        try {
            $statement = $pdo->prepare('UPDATE users SET email = ?, display_name = ?, bio = ? WHERE id = ?');
            $statement->execute([$email, $displayName, $bio, $userId]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                respond(409, ['error' => 'That email address is already in use.']);
            }
            throw $error;
        }

        respond(200, ['ok' => true, 'displayName' => $displayName, 'email' => $email]);
    }

    if ($action === 'avatar' && $method === 'GET') {
        $userId = requireUserId();
        $statement = $pdo->prepare('SELECT avatar_mime, avatar_data FROM users WHERE id = ?');
        $statement->execute([$userId]);
        $avatar = $statement->fetch();
        if (!$avatar || $avatar['avatar_mime'] === null || $avatar['avatar_data'] === null) {
            respond(404, ['error' => 'No profile picture has been uploaded.']);
        }

        header_remove('Content-Type');
        header('Content-Type: ' . $avatar['avatar_mime']);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $avatar['avatar_data'];
        exit;
    }

    if ($action === 'avatar' && $method === 'POST') {
        $userId = requireUserId();
        $file = $_FILES['picture'] ?? null;
        if (!$file) {
            respond(400, ['error' => 'Choose an image to upload.']);
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            respond(400, ['error' => 'Profile pictures must be 2 MB or smaller.']);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            respond(400, ['error' => 'The profile picture could not be uploaded. Try again.']);
        }
        if ($file['size'] < 1 || $file['size'] > 2 * 1024 * 1024) {
            respond(400, ['error' => 'Profile pictures must be 2 MB or smaller.']);
        }

        $imageData = file_get_contents($file['tmp_name']);
        $imageInfo = $imageData === false ? false : getimagesizefromstring($imageData);
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $imageData === false ? false : $fileInfo->buffer($imageData);
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!$imageInfo || !$mime || !in_array($mime, $allowedMimes, true) || $imageInfo['mime'] !== $mime) {
            respond(400, ['error' => 'Upload a valid JPEG, PNG, or WebP image.']);
        }
        if ($imageInfo[0] > 2048 || $imageInfo[1] > 2048 || $imageInfo[0] * $imageInfo[1] > 4000000) {
            respond(400, ['error' => 'Profile pictures must be no larger than 2048 × 2048 pixels.']);
        }

        $statement = $pdo->prepare('UPDATE users SET avatar_mime = ?, avatar_data = ? WHERE id = ?');
        $statement->execute([$mime, $imageData, $userId]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'progress' && $method === 'GET') {
        $userId = requireUserId();
        $statement = $pdo->prepare('SELECT score, elapsed_seconds, run_id FROM game_progress WHERE user_id = ?');
        $statement->execute([$userId]);
        $progress = $statement->fetch();
        respond(200, [
            'progress' => $progress ? [
                'score' => (int) $progress['score'],
                'elapsedSeconds' => (float) $progress['elapsed_seconds'],
                'runId' => $progress['run_id'],
            ] : null,
        ]);
    }

    if ($action === 'progress' && $method === 'PUT') {
        $userId = requireUserId();
        $body = readJsonBody();
        $score = filter_var($body['score'] ?? null, FILTER_VALIDATE_INT);
        $elapsedSeconds = filter_var($body['elapsedSeconds'] ?? null, FILTER_VALIDATE_FLOAT);
        $runId = (string) ($body['runId'] ?? '');
        if (!preg_match('/^[a-f0-9-]{36}$/i', $runId)) {
            respond(400, ['error' => 'Progress run identifier is invalid.']);
        }
        if ($score === false || $score < 0 || $score > 100000) {
            respond(400, ['error' => 'Progress score is invalid.']);
        }
        if ($elapsedSeconds === false || $elapsedSeconds < 0 || $elapsedSeconds >= 90) {
            respond(400, ['error' => 'Progress time is invalid.']);
        }

        $statement = $pdo->prepare(
            'INSERT INTO game_progress (user_id, score, elapsed_seconds, run_id) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE score = VALUES(score), elapsed_seconds = VALUES(elapsed_seconds), run_id = VALUES(run_id)'
        );
        $statement->execute([$userId, $score, round($elapsedSeconds, 1), $runId]);
        respond(200, ['ok' => true]);
    }

    if ($action === 'finish' && $method === 'POST') {
        $userId = requireUserId();
        $body = readJsonBody();
        $score = filter_var($body['score'] ?? null, FILTER_VALIDATE_INT);
        $runId = (string) ($body['runId'] ?? '');
        if ($score === false || $score < 0 || $score > 100000) {
            respond(400, ['error' => 'Final score is invalid.']);
        }
        if (!preg_match('/^[a-f0-9-]{36}$/i', $runId)) {
            respond(400, ['error' => 'Run identifier is invalid.']);
        }

        $pdo->beginTransaction();
        $statement = $pdo->prepare('UPDATE users SET best_score = GREATEST(best_score, ?) WHERE id = ?');
        $statement->execute([$score, $userId]);
        $statement = $pdo->prepare(
            'INSERT IGNORE INTO game_runs (user_id, run_id, game_slug, game_name, score)
             VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$userId, $runId, 'pop-the-bubbles', 'Pop the Bubbles!', $score]);
        $statement = $pdo->prepare('DELETE FROM game_progress WHERE user_id = ? AND run_id = ?');
        $statement->execute([$userId, $runId]);
        $statement = $pdo->prepare('SELECT best_score FROM users WHERE id = ?');
        $statement->execute([$userId]);
        $bestScore = (int) $statement->fetchColumn();
        $pdo->commit();
        respond(200, ['bestScore' => $bestScore]);
    }

    respond(404, ['error' => 'API action not found.']);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log((string) $error);
    if ($error instanceof PDOException) {
        $mysqlErrorCode = (int) ($error->errorInfo[1] ?? $error->getCode());
        if ($mysqlErrorCode === 2002 || $mysqlErrorCode === 2003) {
            respond(503, ['error' => 'MySQL is not running. Start MySQL in the XAMPP Control Panel, then reload this page.']);
        }
        if ($mysqlErrorCode === 1045) {
            respond(503, ['error' => 'MySQL rejected the account service connection. Check DB_USER and DB_PASSWORD in the XAMPP Apache environment.']);
        }
    }
    respond(500, ['error' => 'The account service encountered a problem. Check the XAMPP/PHP error log.']);
}
