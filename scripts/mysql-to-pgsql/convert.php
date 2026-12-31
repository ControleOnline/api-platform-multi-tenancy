<?php
/**
 * Converte o banco central MySQL/MariaDB (control2_mt) em SQL para o Postgres do Supabase.
 * Somente leitura no MySQL. Imprime SQL no stdout (nao executa nada no Postgres).
 *
 *   MT_MYSQL_HOST MT_MYSQL_PORT MT_MYSQL_NAME MT_MYSQL_USER MT_MYSQL_PASSWORD   (leitura)
 *   php convert.php [--schema=public] [--reencrypt] [--no-schema] > carga.sql
 *   php convert.php --checksum        # contagens e hash dos dados nao secretos
 *   php convert.php --checksum=pgsql  # o mesmo hash no Postgres (TENANCY_PG_HOST/PORT/NAME/USER/PASSWORD), para comparar
 *
 * Sem --reencrypt: servers.password recebe um PLACEHOLDER cifrado com chave descartavel
 * (carga de teste, nenhuma senha de cliente sai do servidor).
 * Com --reencrypt: exige TENANCY_SECRET (AES do MySQL) e TENANCY_PG_KEY (base64, 32 bytes);
 * decifra no MySQL com AES_DECRYPT e recifra com sodium secretbox em memoria.
 */
$opts = getopt('', ['schema::', 'reencrypt', 'no-schema', 'checksum::']);
$schema = preg_replace('/[^a-z0-9_]/i', '', $opts['schema'] ?? 'public') ?: 'public';
$env = static fn (string $k, string $d = ''): string => (string) (getenv($k) ?: $d);

$fromPgsql = ($opts['checksum'] ?? null) === 'pgsql';
$pdo = $fromPgsql ? new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $env('TENANCY_PG_HOST'), $env('TENANCY_PG_PORT', '5432'), $env('TENANCY_PG_NAME', 'postgres'), $env('TENANCY_PG_SSLMODE', 'require')),
    $env('TENANCY_PG_USER'), $env('TENANCY_PG_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]
) : new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env('MT_MYSQL_HOST', '127.0.0.1'), $env('MT_MYSQL_PORT', '3306'), $env('MT_MYSQL_NAME', 'control2_mt')),
    $env('MT_MYSQL_USER'), $env('MT_MYSQL_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$tables = [
    'servers'   => ['id','driver','port','host','db_name','db_instance','user','password','connection_hash','health_uri','monitor_frequency','monitor_type'],
    'tenancies' => ['id','server_id','app_host','installation_status','monitored','monitor_frequency','monitor_type'],
    'cron_jobs' => ['id','scope','title','description','enabled','cron_expression','command','arguments','last_execution_at','last_status','created_at','updated_at'],
];
$bool = ['monitored', 'enabled'];
$secretCols = ['password'];

if (isset($opts['checksum'])) {
    foreach ($tables as $t => $cols) {
        $plain = array_values(array_diff($cols, $secretCols));
        $quote = $fromPgsql ? '"' : '`';
        $rows = $pdo->query(sprintf(
            'SELECT %s FROM %s ORDER BY id',
            implode(',', array_map(fn ($c) => $quote . $c . $quote, $plain)),
            $fromPgsql ? "$schema.$t" : "`$t`"
        ))->fetchAll(PDO::FETCH_ASSOC);
        // Booleans and JSON are written differently by each database; hash the same text for both.
        $text = static fn (string $c, mixed $v): string => match (true) {
            $v === null => '',
            in_array($c, $bool, true) => $v ? '1' : '0',
            $c === 'arguments' => json_encode(json_decode((string) $v, true)),
            default => rtrim((string) $v),
        };
        $acc = array_map(fn ($r) => implode('|', array_map($text, array_keys($r), $r)), $rows);
        printf("%s\t%d\t%s\n", $t, count($rows), md5(implode("\n", $acc)));
    }
    exit(0);
}

$reencrypt = isset($opts['reencrypt']);
if ($reencrypt) {
    $secret = $env('TENANCY_SECRET');
    $key = base64_decode($env('TENANCY_PG_KEY'), true);
    if ($secret === '' || $key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        fwrite(STDERR, "--reencrypt exige TENANCY_SECRET e TENANCY_PG_KEY (base64, 32 bytes)\n");
        exit(2);
    }
} else {
    $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES); // descartada
}
$seal = static function (string $plain) use ($key): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return $nonce . sodium_crypto_secretbox($plain, $nonce, $key);
};

$lit = static function (mixed $v, string $col) use ($bool): string {
    if ($v === null) {
        return 'NULL';
    }
    if (in_array($col, $bool, true)) {
        return ((int) $v) ? 'true' : 'false';
    }
    if (is_int($v) || (is_string($v) && preg_match('/^-?\d+$/', $v) && in_array($col, ['id','server_id','port','monitor_frequency'], true))) {
        return (string) (int) $v;
    }
    return "'" . str_replace("'", "''", (string) $v) . "'";
};

echo "-- gerado por convert.php em " . date('c') . ($reencrypt ? " (senhas recifradas)\n" : " (senhas = PLACEHOLDER; carga de teste)\n");
echo "BEGIN;\n";
if (!isset($opts['no-schema'])) {
    echo str_replace('__SCHEMA__', $schema, file_get_contents(__DIR__ . '/schema.sql')), "\n";
}
foreach (array_reverse(array_keys($tables)) as $t) {
    echo "DELETE FROM $schema.$t;\n";
}
foreach ($tables as $t => $cols) {
    $select = array_map(fn ($c) => $c === 'password' && $reencrypt ? "AES_DECRYPT(`password`, " . $pdo->quote($secret) . ") AS `password`" : "`$c`", $cols);
    foreach ($pdo->query(sprintf('SELECT %s FROM `%s` ORDER BY id', implode(',', $select), $t)) as $row) {
        $vals = [];
        foreach ($cols as $c) {
            if ($c === 'password') {
                if ($reencrypt && $row[$c] === null) {
                    fwrite(STDERR, "senha nao decifravel em servers id={$row['id']}\n");
                    exit(3);
                }
                $vals[] = "'\\x" . bin2hex($seal($reencrypt ? (string) $row[$c] : 'PLACEHOLDER-NOT-A-PASSWORD')) . "'";
                continue;
            }
            $vals[] = $lit($row[$c], $c);
        }
        printf("INSERT INTO %s.%s (%s) OVERRIDING SYSTEM VALUE VALUES (%s);\n", $schema, $t, implode(',', array_map(fn ($c) => $c === 'user' ? '"user"' : $c, $cols)), implode(',', $vals));
    }
    printf("SELECT setval(pg_get_serial_sequence('%s.%s','id'), COALESCE((SELECT MAX(id) FROM %s.%s),0)+1, false);\n", $schema, $t, $schema, $t);
}
echo "COMMIT;\n";
