<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

function database_config(): array
{
    $default = [
        'type' => 'sqlite',
        'host' => '',
        'port' => '3306',
        'name' => '',
        'user' => '',
        'password' => '',
    ];
    if (!is_file(DATABASE_CONFIG_PATH)) return $default;
    try {
        $stored = require DATABASE_CONFIG_PATH;
        if (!is_array($stored)) throw new RuntimeException('La configuration de la base est invalide.');
        $type = (string)($stored['type'] ?? 'sqlite');
        if (!in_array($type, ['sqlite', 'mysql', 'mariadb'], true)) throw new RuntimeException('Le type de base enregistré est invalide.');
        return array_merge($default, [
            'type' => $type,
            'host' => trim((string)($stored['host'] ?? '')),
            'port' => (string)($stored['port'] ?? '3306'),
            'name' => trim((string)($stored['name'] ?? '')),
            'user' => (string)($stored['user'] ?? ''),
            'password' => (string)($stored['password'] ?? ''),
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('Impossible de lire la configuration de la base.', 0, $e);
    }
}

function database_validate_config(array $input): array
{
    $type = strtolower(trim((string)($input['type'] ?? 'sqlite')));
    if (!in_array($type, ['sqlite', 'mysql', 'mariadb'], true)) {
        throw new RuntimeException('Type de base de données invalide.');
    }
    if ($type === 'sqlite') return ['type' => 'sqlite', 'host' => '', 'port' => '3306', 'name' => '', 'user' => '', 'password' => ''];

    $host = trim((string)($input['host'] ?? ''));
    $port = (string)($input['port'] ?? '3306');
    $name = trim((string)($input['name'] ?? ''));
    $user = (string)($input['user'] ?? '');
    $password = (string)($input['password'] ?? '');
    if ($host === '' || $name === '' || $user === '') throw new RuntimeException('Hôte, nom de base et utilisateur sont obligatoires.');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,254}$/', $host)) throw new RuntimeException('L’hôte de la base contient des caractères invalides.');
    if (!preg_match('/^[1-9][0-9]{0,4}$/', $port) || (int)$port > 65535) throw new RuntimeException('Le port de la base est invalide.');
    if (!preg_match('/^[A-Za-z0-9_$.-]+$/', $name)) throw new RuntimeException('Le nom de la base contient des caractères invalides.');
    if (strlen($host) > 255 || strlen($user) > 128 || strlen($password) > 1024) throw new RuntimeException('Les informations de connexion sont trop longues.');
    return ['type' => $type, 'host' => $host, 'port' => $port, 'name' => $name, 'user' => $user, 'password' => $password];
}

function database_dsn(array $config): string
{
    if (($config['type'] ?? 'sqlite') === 'sqlite') return 'sqlite:' . DB_PATH;
    return 'mysql:host=' . $config['host'] . ';port=' . $config['port'] . ';dbname=' . $config['name'] . ';charset=utf8mb4';
}

function database_connect(array $config): PDO
{
    $config = database_validate_config($config);
    $pdo = new PDO(database_dsn($config), $config['type'] === 'sqlite' ? null : $config['user'], $config['type'] === 'sqlite' ? null : $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($config['type'] !== 'sqlite') {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    } else {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // Avec WAL, NORMAL évite une écriture forcée sur le disque à chaque modification, sans risque d'abîmer la base.
        $pdo->exec('PRAGMA synchronous = NORMAL');
        if (is_file(DB_PATH)) @chmod(DB_PATH, 0600);
    }
    return $pdo;
}

function database_save_config(array $config): void
{
    $config = database_validate_config($config);
    $directory = dirname(DATABASE_CONFIG_PATH);
    if (!is_dir($directory) && !@mkdir($directory, 0750, true)) throw new RuntimeException('Le dossier data ne peut pas être créé.');
    $content = "<?php\n// Fichier généré automatiquement par l’installation Atlas.\nreturn " . var_export($config, true) . ";\n";
    if (@file_put_contents(DATABASE_CONFIG_PATH, $content, LOCK_EX) === false) throw new RuntimeException('Impossible d’enregistrer la configuration de la base.');
    @chmod(DATABASE_CONFIG_PATH, 0600);
    db_reset();
}

function database_test(array $config): void
{
    $pdo = database_connect($config);
    if (($config['type'] ?? 'sqlite') !== 'sqlite') $pdo->query('SELECT 1')->fetchColumn();
}

function db(): PDO
{
    if (($GLOBALS['atlas_pdo'] ?? null) instanceof PDO) return $GLOBALS['atlas_pdo'];
    $config = database_config();
    try {
        $GLOBALS['atlas_pdo'] = database_connect($config);
        upgrade_schema($GLOBALS['atlas_pdo']);
        return $GLOBALS['atlas_pdo'];
    } catch (Throwable $e) {
        $GLOBALS['atlas_pdo'] = null;
        throw new RuntimeException('Impossible de se connecter à la base de données. Vérifiez la configuration et les droits.', 0, $e);
    }
}

function db_reset(): void
{
    $GLOBALS['atlas_pdo'] = null;
}

function db_driver(?PDO $pdo = null): string
{
    $pdo ??= db();
    return (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function db_table_names(?PDO $pdo = null): array
{
    $pdo ??= db();
    if (db_driver($pdo) === 'sqlite') return $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

function db_table_columns(PDO $pdo, string $table): array
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) return [];
    if (db_driver($pdo) === 'sqlite') {
        $rows = $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll();
        return array_map(static fn(array $column): string => (string)($column['name'] ?? ''), $rows ?: []);
    }
    $rows = $pdo->query('DESCRIBE `' . $table . '`')->fetchAll();
    return array_map(static fn(array $column): string => (string)($column['Field'] ?? ''), $rows ?: []);
}

function db_insert_ignore_prefix(): string
{
    return db_driver() === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
}

function db_insert_ignore_sql(string $table, string $columns, string $values): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) || !preg_match('/^[A-Za-z0-9_, ]+$/', $columns)) throw new InvalidArgumentException('Identifiant SQL invalide.');
    return db_insert_ignore_prefix() . $table . ' (' . $columns . ') VALUES ' . $values;
}

// Vérifier toutes les tables à chaque page coûtait des dizaines de requêtes : on ne le fait que si db.php a changé.
// La marque est dans la base elle-même, pour rester juste si une ancienne sauvegarde est restaurée.
function upgrade_schema(PDO $pdo): void
{
    $version = (int)hexdec(hash_file('crc32b', __FILE__)) & 0x7fffffff;
    if (db_driver($pdo) === 'sqlite') {
        if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() === $version) return;
        ensure_base_schema($pdo);
        if (schema_complete($pdo)) $pdo->exec('PRAGMA user_version = ' . $version);
        return;
    }
    try {
        if ((int)$pdo->query('SELECT version FROM schema_version')->fetchColumn() === $version) return;
    } catch (PDOException $ignored) {
        // Première ouverture avec cette version : la table n'existe pas encore.
    }
    ensure_base_schema($pdo);
    if (!schema_complete($pdo)) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, version INT UNSIGNED NOT NULL) ENGINE=InnoDB');
    $pdo->exec('REPLACE INTO schema_version (id, version) VALUES (1, ' . $version . ')');
}

// La migration vers les listes peut échouer sans bruit : dans ce cas, on la retente à la page suivante.
function schema_complete(PDO $pdo): bool
{
    return $pdo->query('SELECT 1 FROM tasks WHERE list_id IS NULL LIMIT 1')->fetchColumn() === false;
}

function ensure_base_schema(PDO $pdo): void
{
    if (db_driver($pdo) === 'sqlite') {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL COLLATE NOCASE UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'member', is_active INTEGER NOT NULL DEFAULT 1, last_login_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS workspaces (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', color TEXT NOT NULL DEFAULT '#5c9973', owner_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS workspace_members (workspace_id INTEGER NOT NULL REFERENCES workspaces(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, role TEXT NOT NULL DEFAULT 'member', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(workspace_id, user_id));
CREATE TABLE IF NOT EXISTS projects (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NULL REFERENCES workspaces(id) ON DELETE SET NULL, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', color TEXT NOT NULL DEFAULT '#5c9973', status TEXT NOT NULL DEFAULT 'active', owner_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS project_members (project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, PRIMARY KEY(project_id, user_id));
CREATE TABLE IF NOT EXISTS tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, title TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'backlog', position INTEGER NOT NULL DEFAULT 0, priority TEXT NOT NULL DEFAULT 'medium', assignee_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, due_date TEXT NULL, created_by INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, action TEXT NOT NULL, entity_type TEXT NOT NULL, entity_id INTEGER NULL, ip_address TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip_address TEXT NOT NULL, successful INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
SQL);
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'member', is_active TINYINT(1) NOT NULL DEFAULT 1, last_login_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS workspaces (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, description TEXT NOT NULL, color VARCHAR(7) NOT NULL DEFAULT '#5c9973', owner_id INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, CONSTRAINT fk_workspaces_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS workspace_members (workspace_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL DEFAULT 'member', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(workspace_id, user_id), FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS projects (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, workspace_id INT UNSIGNED NULL, name VARCHAR(255) NOT NULL, description TEXT NOT NULL, color VARCHAR(7) NOT NULL DEFAULT '#5c9973', status VARCHAR(20) NOT NULL DEFAULT 'active', owner_id INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE SET NULL, FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS project_members (project_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, PRIMARY KEY(project_id, user_id), FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS tasks (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, title VARCHAR(255) NOT NULL, description TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'backlog', position INT NOT NULL DEFAULT 0, priority VARCHAR(20) NOT NULL DEFAULT 'medium', assignee_id INT UNSIGNED NULL, due_date DATE NULL, created_by INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL, FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, action VARCHAR(100) NOT NULL, entity_type VARCHAR(100) NOT NULL, entity_id INT NULL, ip_address VARCHAR(45) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, ip_address VARCHAR(45) NOT NULL, successful TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    // Réparer les installations plus anciennes qui possèdent déjà des tables
    // mais pas encore les colonnes ajoutées avec les espaces de travail.
    $tables = db_table_names($pdo);
    $driver = db_driver($pdo);
    $addColumn = static function (string $table, string $column, string $definition) use ($pdo): void {
        if (!in_array($table, db_table_names($pdo), true)) return;
        if (in_array($column, db_table_columns($pdo, $table), true)) return;
        $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
    };
    if ($driver === 'sqlite') {
        $addColumn('workspaces', 'color', "TEXT NOT NULL DEFAULT '#5c9973'");
        $addColumn('projects', 'workspace_id', 'INTEGER NULL');
        $addColumn('projects', 'revision', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('workspace_members', 'role', "TEXT NOT NULL DEFAULT 'member'");
        $addColumn('tasks', 'position', 'INTEGER NOT NULL DEFAULT 0');
    } else {
        $addColumn('workspaces', 'color', "VARCHAR(7) NOT NULL DEFAULT '#5c9973'");
        $addColumn('projects', 'workspace_id', 'INT UNSIGNED NULL');
        $addColumn('projects', 'revision', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('workspace_members', 'role', "VARCHAR(20) NOT NULL DEFAULT 'member'");
        $addColumn('tasks', 'position', 'INT NOT NULL DEFAULT 0');
    }

    // Listes : chaque tableau (projet) possède ses propres colonnes.
    if ($driver === 'sqlite') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lists (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, name TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $addColumn('tasks', 'list_id', 'INTEGER NULL REFERENCES lists(id) ON DELETE CASCADE');
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lists (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, name VARCHAR(255) NOT NULL, position INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $addColumn('tasks', 'list_id', 'INT UNSIGNED NULL');
    }
    migrate_tasks_to_lists($pdo);
    // Permissions personnalisées d'un compte (JSON) : seulement ce qui diffère de son rôle.
    $addColumn('users', 'permissions', 'TEXT NULL');
    // Connexion par code et A2F (app/twofa.php).
    $addColumn('users', 'login_mode', $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'password'" : "VARCHAR(10) NOT NULL DEFAULT 'password'");
    $addColumn('users', 'twofa_email', $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0');
    $addColumn('users', 'totp_secret', $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(64) NULL');
    $addColumn('users', 'totp_last_step', $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'BIGINT NOT NULL DEFAULT 0');
    $addColumn('users', 'recovery_codes', 'TEXT NULL');
    // Augmenté pour déconnecter tous les appareils du compte.
    $addColumn('users', 'session_version', $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT UNSIGNED NOT NULL DEFAULT 0');
    // Thème du compte et ses propres couleurs (app/theme.php) ; couleur facultative d'une liste.
    $addColumn('users', 'theme', 'VARCHAR(40) NULL');
    $addColumn('users', 'custom_theme', 'VARCHAR(40) NULL');
    $addColumn('lists', 'color', 'VARCHAR(7) NULL');
    // Tri automatique d'une liste : quand, selon quoi, et le dernier jour où il a été fait (run_list_sorts).
    $addColumn('lists', 'sort_every', 'VARCHAR(10) NULL');
    $addColumn('lists', 'sort_by', 'VARCHAR(10) NULL');
    $addColumn('lists', 'sorted_on', $driver === 'sqlite' ? 'TEXT NULL' : 'DATE NULL');
    // Réglages personnels d'une liste : réduite, épinglée, suivie.
    $pdo->exec($driver === 'sqlite'
        ? 'CREATE TABLE IF NOT EXISTS list_prefs (list_id INTEGER NOT NULL REFERENCES lists(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, collapsed INTEGER NOT NULL DEFAULT 0, pinned INTEGER NOT NULL DEFAULT 0, watched INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(list_id, user_id))'
        : 'CREATE TABLE IF NOT EXISTS list_prefs (list_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, collapsed TINYINT(1) NOT NULL DEFAULT 0, pinned TINYINT(1) NOT NULL DEFAULT 0, watched TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(list_id, user_id), FOREIGN KEY (list_id) REFERENCES lists(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    // Photo de profil : nom du fichier dans data/uploads.
    $addColumn('users', 'avatar', 'VARCHAR(32) NULL');

    // Fonctionnalités des cartes : étiquettes, membres de carte, checklists, commentaires, activité, favoris.
    $hadLabels = in_array('labels', $tables, true);
    if ($driver === 'sqlite') {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS labels (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, name TEXT NOT NULL DEFAULT '', color TEXT NOT NULL DEFAULT 'green', position INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS card_labels (task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, label_id INTEGER NOT NULL REFERENCES labels(id) ON DELETE CASCADE, PRIMARY KEY(task_id, label_id));
CREATE TABLE IF NOT EXISTS card_members (task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, PRIMARY KEY(task_id, user_id));
CREATE TABLE IF NOT EXISTS checklists (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, title TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS checklist_items (id INTEGER PRIMARY KEY AUTOINCREMENT, checklist_id INTEGER NOT NULL REFERENCES checklists(id) ON DELETE CASCADE, text TEXT NOT NULL, done INTEGER NOT NULL DEFAULT 0, position INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS comments (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, body TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS card_events (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, text TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE IF NOT EXISTS board_stars (user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, PRIMARY KEY(user_id, project_id));
SQL);
        $addColumn('tasks', 'due_done', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('tasks', 'cover', 'TEXT NULL');
        $addColumn('tasks', 'archived', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('lists', 'archived', 'INTEGER NOT NULL DEFAULT 0');
        $pdo->exec("CREATE TABLE IF NOT EXISTS attachments (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, filename TEXT NOT NULL, stored_name TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $addColumn('tasks', 'completed', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('tasks', 'cover_attachment_id', 'INTEGER NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS whiteboard_images (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, stored_name TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS whiteboards (project_id INTEGER PRIMARY KEY REFERENCES projects(id) ON DELETE CASCADE, data TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS automations (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE, kind TEXT NOT NULL DEFAULT 'rule', name TEXT NOT NULL, trigger_type TEXT NULL, trigger_list_id INTEGER NOT NULL DEFAULT 0, actions TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, only_added INTEGER NOT NULL DEFAULT 0, members_only INTEGER NOT NULL DEFAULT 0, created_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $addColumn('automations', 'only_added', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('automations', 'members_only', 'INTEGER NOT NULL DEFAULT 0');
        $addColumn('automations', 'trigger_user_id', 'INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('CREATE TABLE IF NOT EXISTS card_buttons (task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE, automation_id INTEGER NOT NULL REFERENCES automations(id) ON DELETE CASCADE, removed INTEGER NOT NULL DEFAULT 0, PRIMARY KEY(task_id, automation_id))');
        $addColumn('card_buttons', 'removed', 'INTEGER NOT NULL DEFAULT 0');
        $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, actor_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL, task_id INTEGER NULL REFERENCES tasks(id) ON DELETE CASCADE, type TEXT NOT NULL DEFAULT 'info', text TEXT NOT NULL, read_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    } else {
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $pdo->exec('CREATE TABLE IF NOT EXISTS labels (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL DEFAULT \'\', color VARCHAR(20) NOT NULL DEFAULT \'green\', position INT NOT NULL DEFAULT 0, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS card_labels (task_id INT UNSIGNED NOT NULL, label_id INT UNSIGNED NOT NULL, PRIMARY KEY(task_id, label_id), FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (label_id) REFERENCES labels(id) ON DELETE CASCADE)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS card_members (task_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, PRIMARY KEY(task_id, user_id), FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS checklists (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, task_id INT UNSIGNED NOT NULL, title VARCHAR(255) NOT NULL, position INT NOT NULL DEFAULT 0, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS checklist_items (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, checklist_id INT UNSIGNED NOT NULL, text VARCHAR(500) NOT NULL, done TINYINT(1) NOT NULL DEFAULT 0, position INT NOT NULL DEFAULT 0, FOREIGN KEY (checklist_id) REFERENCES checklists(id) ON DELETE CASCADE)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS comments (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, task_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS card_events (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, task_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, text VARCHAR(500) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS board_stars (user_id INT UNSIGNED NOT NULL, project_id INT UNSIGNED NOT NULL, PRIMARY KEY(user_id, project_id), FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE)' . $engine);
        $addColumn('tasks', 'due_done', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('tasks', 'cover', 'VARCHAR(20) NULL');
        $addColumn('tasks', 'archived', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('lists', 'archived', 'TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('CREATE TABLE IF NOT EXISTS attachments (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, task_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, filename VARCHAR(255) NOT NULL, stored_name VARCHAR(64) NOT NULL, mime VARCHAR(100) NOT NULL, size INT UNSIGNED NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $addColumn('tasks', 'completed', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('tasks', 'cover_attachment_id', 'INT UNSIGNED NULL');
        $pdo->exec('CREATE TABLE IF NOT EXISTS whiteboard_images (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, stored_name VARCHAR(64) NOT NULL, mime VARCHAR(100) NOT NULL, size INT UNSIGNED NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS whiteboards (project_id INT UNSIGNED NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, revision INT UNSIGNED NOT NULL DEFAULT 0, updated_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $pdo->exec('CREATE TABLE IF NOT EXISTS automations (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, project_id INT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT \'rule\', name VARCHAR(100) NOT NULL, trigger_type VARCHAR(30) NULL, trigger_list_id INT UNSIGNED NOT NULL DEFAULT 0, actions TEXT NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 1, only_added TINYINT(1) NOT NULL DEFAULT 0, members_only TINYINT(1) NOT NULL DEFAULT 0, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE, FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL)' . $engine);
        $addColumn('automations', 'only_added', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('automations', 'members_only', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('automations', 'trigger_user_id', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $pdo->exec('CREATE TABLE IF NOT EXISTS card_buttons (task_id INT UNSIGNED NOT NULL, automation_id INT UNSIGNED NOT NULL, removed TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY(task_id, automation_id), FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE, FOREIGN KEY (automation_id) REFERENCES automations(id) ON DELETE CASCADE)' . $engine);
        $addColumn('card_buttons', 'removed', 'TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('CREATE TABLE IF NOT EXISTS notifications (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, actor_id INT UNSIGNED NULL, task_id INT UNSIGNED NULL, type VARCHAR(20) NOT NULL DEFAULT \'info\', text VARCHAR(600) NOT NULL, read_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL, FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE CASCADE)' . $engine);
    }
    if (!$hadLabels) migrate_priority_and_assignee($pdo);
    // Version recadrée d'une image, utilisée comme couverture ; l'original reste entier.
    $addColumn('attachments', 'cover_name', 'VARCHAR(32) NULL');
    // Diagramme de Gantt : début d'une carte ; dates et personne d'une sous-tâche (élément de checklist).
    $dateType = $driver === 'sqlite' ? 'TEXT NULL' : 'DATE NULL';
    $addColumn('tasks', 'start_date', $dateType);
    $addColumn('checklist_items', 'start_date', $dateType);
    $addColumn('checklist_items', 'due_date', $dateType);
    $addColumn('checklist_items', 'user_id', $driver === 'sqlite' ? 'INTEGER NULL' : 'INT UNSIGNED NULL');

    $indexes = [
        'CREATE INDEX idx_tasks_project_status ON tasks(project_id, status)',
        'CREATE INDEX idx_tasks_project_status_position ON tasks(project_id, status, position, id)',
        'CREATE INDEX idx_tasks_list_position ON tasks(list_id, position, id)',
        'CREATE INDEX idx_lists_project_position ON lists(project_id, position, id)',
        'CREATE INDEX idx_projects_workspace ON projects(workspace_id)',
        'CREATE INDEX idx_notifications_user ON notifications(user_id, read_at)',
        'CREATE INDEX idx_workspace_members_user ON workspace_members(user_id)',
        'CREATE INDEX idx_audit_created ON audit_logs(created_at)',
        'CREATE INDEX idx_login_ip_created ON login_attempts(ip_address, created_at)',
        'CREATE INDEX idx_login_email_created ON login_attempts(email, created_at)',
    ];
    // MySQL indexe lui-même les clés étrangères, pas SQLite : sans eux, chaque carte relisait tous les commentaires.
    if ($driver === 'sqlite') {
        foreach (['comments' => 'task_id', 'card_events' => 'task_id', 'attachments' => 'task_id', 'checklists' => 'task_id', 'checklist_items' => 'checklist_id', 'labels' => 'project_id', 'card_labels' => 'label_id', 'card_members' => 'user_id', 'card_buttons' => 'automation_id', 'project_members' => 'user_id', 'automations' => 'project_id', 'notifications' => 'task_id', 'whiteboard_images' => 'project_id'] as $table => $column) {
            $indexes[] = 'CREATE INDEX idx_' . $table . '_' . $column . ' ON ' . $table . '(' . $column . ')';
        }
    }
    foreach ($indexes as $indexSql) {
        try { $pdo->exec($indexSql); } catch (Throwable $ignored) { }
    }
}

const DEFAULT_LISTS = ['backlog' => 'À faire', 'progress' => 'En cours', 'review' => 'En revue', 'done' => 'Terminé'];

function create_default_lists(PDO $pdo, int $projectId): array
{
    $ids = [];
    $insert = $pdo->prepare('INSERT INTO lists (project_id, name, position) VALUES (?, ?, ?)');
    $position = 0;
    foreach (DEFAULT_LISTS as $status => $name) {
        $insert->execute([$projectId, $name, $position++]);
        $ids[$status] = (int)$pdo->lastInsertId();
    }
    return $ids;
}

// Migration unique : les anciennes colonnes fixes (statuts) deviennent des listes.
// Ne fait rien (une seule requête légère) quand toutes les tâches ont déjà une liste.
function migrate_tasks_to_lists(PDO $pdo): void
{
    try {
        $pending = (int)$pdo->query('SELECT COUNT(*) FROM tasks WHERE list_id IS NULL')->fetchColumn();
        if ($pending === 0) return;
        $projectIds = $pdo->query('SELECT DISTINCT project_id FROM tasks WHERE list_id IS NULL')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($projectIds as $projectId) {
            $projectId = (int)$projectId;
            $pdo->beginTransaction();
            $existing = $pdo->prepare('SELECT id FROM lists WHERE project_id = ? ORDER BY position, id');
            $existing->execute([$projectId]);
            $listIds = $existing->fetchAll(PDO::FETCH_COLUMN);
            if (!$listIds) {
                $byStatus = create_default_lists($pdo, $projectId);
            } else {
                $byStatus = [];
                foreach (array_keys(DEFAULT_LISTS) as $i => $status) $byStatus[$status] = (int)($listIds[min($i, count($listIds) - 1)]);
            }
            $tasks = $pdo->prepare('SELECT id, status FROM tasks WHERE project_id = ? AND list_id IS NULL ORDER BY position, id');
            $tasks->execute([$projectId]);
            $positions = [];
            $update = $pdo->prepare('UPDATE tasks SET list_id = ?, position = ? WHERE id = ?');
            foreach ($tasks->fetchAll() as $task) {
                $listId = $byStatus[(string)$task['status']] ?? $byStatus['backlog'];
                if (!isset($positions[$listId])) {
                    $max = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM tasks WHERE list_id = ?');
                    $max->execute([$listId]);
                    $positions[$listId] = (int)$max->fetchColumn();
                }
                $update->execute([$listId, $positions[$listId]++, (int)$task['id']]);
            }
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        atlas_debug_log($e);
    }
}

const UPLOAD_DIR = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'uploads';
const UPLOAD_MAX_BYTES = 10 * 1024 * 1024;
const CROPPED_MAX_BYTES = 2 * 1024 * 1024;
const UPLOAD_IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

const LABEL_COLORS = ['green' => 'Vert', 'yellow' => 'Jaune', 'orange' => 'Orange', 'red' => 'Rouge', 'purple' => 'Violet', 'blue' => 'Bleu', 'sky' => 'Ciel', 'lime' => 'Citron vert', 'pink' => 'Rose', 'black' => 'Gris'];

function create_default_labels(PDO $pdo, int $projectId): array
{
    $ids = [];
    $insert = $pdo->prepare('INSERT INTO labels (project_id, name, color, position) VALUES (?, ?, ?, ?)');
    foreach ([['Basse', 'green'], ['Moyenne', 'yellow'], ['', 'orange'], ['Haute', 'red'], ['', 'purple'], ['', 'blue']] as $i => [$name, $color]) {
        $insert->execute([$projectId, $name, $color, $i]);
        $ids[$color] = (int)$pdo->lastInsertId();
    }
    return $ids;
}

// Migration unique : la priorité devient une étiquette et le responsable un membre de carte.
function migrate_priority_and_assignee(PDO $pdo): void
{
    try {
        $pdo->beginTransaction();
        $link = $pdo->prepare(db_insert_ignore_prefix() . 'card_labels (task_id, label_id) VALUES (?, ?)');
        foreach ($pdo->query('SELECT id FROM projects')->fetchAll(PDO::FETCH_COLUMN) as $projectId) {
            $labelIds = create_default_labels($pdo, (int)$projectId);
            $tasks = $pdo->prepare("SELECT id, priority FROM tasks WHERE project_id = ? AND priority IN ('low', 'high')");
            $tasks->execute([(int)$projectId]);
            foreach ($tasks->fetchAll() as $task) $link->execute([(int)$task['id'], $labelIds[$task['priority'] === 'high' ? 'red' : 'green']]);
        }
        $pdo->exec(db_insert_ignore_prefix() . 'card_members (task_id, user_id) SELECT id, assignee_id FROM tasks WHERE assignee_id IS NOT NULL');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        atlas_debug_log($e);
    }
}

function audit(string $action, string $entityType, ?int $entityId = null): void
{
    try {
        $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $stmt = db()->prepare('INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $action, $entityType, $entityId, $ip]);
    } catch (Throwable $exception) {
        // Logging must never turn a completed user action into a failed request.
        atlas_debug_log($exception);
    }
}

