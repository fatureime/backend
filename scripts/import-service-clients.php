<?php
/**
 * One-off import of service-tracker clients from the consolidated Excel report.
 *
 * Usage (local dev, inside the backend container):
 *   docker compose -f docker-compose.dev.yml cp ~/Downloads/RAPORTI_BIZNESEVE_2026_KONSOLIDUAR.xlsx backend:/tmp/raport.xlsx
 *   docker compose -f docker-compose.dev.yml exec backend php scripts/import-service-clients.php /tmp/raport.xlsx
 *
 * Usage (prod, inside the prod backend container):
 *   php scripts/import-service-clients.php /path/to/RAPORTI_BIZNESEVE_2026_KONSOLIDUAR.xlsx
 *
 * Options:
 *   --tenant-id=N   Import into this tenant (default: the main/admin tenant)
 *   --period=YYYY-MM  Force all rows into this period (default: each row's PERIUDHA column, MM-YYYY)
 *   --prune         Delete tenant clients whose NIPT is NOT in the file (cascades their period rows)
 *   --dry-run       Parse and report only, write nothing
 *
 * Expected sheet columns (matched by header name, any order, all sheets are read):
 *   EMRI, USERNAME (the NIPT), PASSWORD,
 *   PAGA, QIRA, TM, TVSH, LIBRAT ATK, PRANIMI REALIZIMIT,   KOMENTE TJERA,   PERIUDHA
 *
 * Status cell mapping: '+'/'x' => done, '0'/'zero' => zero, '–'/'-'/'SKA' => not_needed, empty => todo
 */

use App\Entity\Client;
use App\Entity\ClientServicePeriod;
use App\Entity\ServicePeriod;
use App\Entity\Tenant;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

if (class_exists(Dotenv::class) && is_file(dirname(__DIR__) . '/.env')) {
    (new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');
}

$args = $argv;
array_shift($args);
$options = ['tenant-id' => null, 'period' => null, 'prune' => false, 'dry-run' => false];
$files = [];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--')) {
        [$key, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
        $options[$key] = $value === true ? true : $value;
    } else {
        $files[] = $arg;
    }
}

$fail = function (string $msg): never {
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
};

if (!$files) {
    $fail('No input file given. Usage: php scripts/import-service-clients.php <file.xlsx> [--tenant-id=N] [--period=YYYY-MM] [--prune] [--dry-run]');
}
$file = $files[0];
if (!is_file($file)) {
    $fail("File not found: $file");
}

$kernel = new Kernel($_SERVER['APP_ENV'] ?? 'dev', (bool) ($_SERVER['APP_DEBUG'] ?? false));
$kernel->boot();
/** @var EntityManagerInterface $em */
$em = $kernel->getContainer()->get('doctrine')->getManager();

// Tenant: explicit id, or the main (admin) tenant
$tenantRepo = $em->getRepository(Tenant::class);
if ($options['tenant-id']) {
    $tenant = $tenantRepo->find((int) $options['tenant-id']);
    if (!$tenant) {
        $fail('Tenant not found: id=' . $options['tenant-id']);
    }
} else {
    $admins = $tenantRepo->findAdminTenants();
    $tenant = $admins[0] ?? null;
    if (!$tenant) {
        $fail('No admin (main) tenant found. Pass --tenant-id=N.');
    }
}
printf("Tenant: #%d %s (is_admin=%s)\n", $tenant->getId(), $tenant->getName(), $tenant->isAdmin() ? 'yes' : 'no');
printf("File: %s%s\n", $file, $options['dry-run'] ? '  [DRY RUN]' : '');

// ---- read the spreadsheet -------------------------------------------------
$spreadsheet = IOFactory::load($file);

/** normalize a header cell: uppercase, trim, collapse whitespace */
$norm = fn ($v) => strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $v)));

// sheet column code => service field on ClientServicePeriod
$serviceCols = [
    'PAGA' => 'paga',
    'QIRA' => 'wr',
    'TM' => 'ql',
    'TVSH' => 'tvsh',
    'LIBRAT ATK' => 'librat_atk',
    'PRANIMI REALIZIMIT' => 'pranimi',
];

$cellToStatus = function ($v): string {
    $v = strtolower(trim((string) $v));
    return match (true) {
        in_array($v, ['+', 'x', 'done', 'kryer'], true) => ClientServicePeriod::STATUS_DONE,
        in_array($v, ['0', 'zero', 'vlera zero'], true) => ClientServicePeriod::STATUS_ZERO,
        in_array($v, ['–', '-', 'ska', 'not_needed', 'nuk ka nevojë'], true) => ClientServicePeriod::STATUS_NOT_NEEDED,
        default => ClientServicePeriod::STATUS_TODO,
    };
};

/** 'MM-YYYY' (or 'YYYY-MM') => ['year'=>…, 'month'=>…, 'label'=>'YYYY-MM'] */
$parsePeriod = function ($v): ?array {
    $v = trim((string) $v);
    if (preg_match('/^(\d{4})-(\d{1,2})$/', $v, $m)) {
        return ['year' => (int) $m[1], 'month' => (int) $m[2], 'label' => sprintf('%04d-%02d', (int) $m[1], (int) $m[2])];
    }
    if (preg_match('/^(\d{1,2})-(\d{4})$/', $v, $m)) {
        return ['year' => (int) $m[2], 'month' => (int) $m[1], 'label' => sprintf('%04d-%02d', (int) $m[2], (int) $m[1])];
    }
    return null;
};

$clientRepo = $em->getRepository(Client::class);
$periodRepo = $em->getRepository(ServicePeriod::class);
$rowRepo = $em->getRepository(ClientServicePeriod::class);

$stats = ['clients_created' => 0, 'clients_updated' => 0, 'rows_created' => 0, 'rows_updated' => 0, 'skipped' => 0];
$seenNipts = [];
$periodCache = [];

$findOrCreatePeriod = function (int $year, int $month) use ($em, $periodRepo, $tenant, &$periodCache, $options): ServicePeriod {
    $label = sprintf('%04d-%02d', $year, $month);
    if (isset($periodCache[$label])) {
        return $periodCache[$label];
    }
    $period = $periodRepo->findByYearMonth($tenant, $year, $month);
    if (!$period) {
        if ($options['dry-run']) {
            $period = new ServicePeriod();
            $period->setTenant($tenant)->setLabel($label)->setYear($year)->setMonth($month);
        } else {
            $period = new ServicePeriod();
            $period->setTenant($tenant)->setLabel($label)->setYear($year)->setMonth($month);
            $em->persist($period);
            $em->flush();
        }
    }
    return $periodCache[$label] = $period;
};

foreach ($spreadsheet->getAllSheets() as $sheet) {
    $rows = $sheet->toArray(null, true, true, false); // values, keep row structure
    if (count($rows) < 2) {
        continue;
    }
    $headerRow = array_shift($rows);
    $colMap = [];
    foreach ($headerRow as $idx => $title) {
        $colMap[$norm($title)] = $idx;
    }
    foreach (['EMRI', 'USERNAME'] as $required) {
        if (!array_key_exists($required, $colMap)) {
            $fail(sprintf('Sheet "%s" is missing required column "%s" (headers: %s)', $sheet->getTitle(), $required, implode(', ', array_keys($colMap))));
        }
    }
    $svcIdx = [];
    foreach ($serviceCols as $header => $field) {
        if (array_key_exists($header, $colMap)) {
            $svcIdx[$field] = $colMap[$header];
        }
    }

    foreach ($rows as $lineNo => $row) {
        $name = trim((string) ($row[$colMap['EMRI']] ?? ''));
        $nipt = trim((string) ($row[$colMap['USERNAME']] ?? ''));
        if ($name === '' && $nipt === '') {
            continue;
        }
        if ($nipt === '') {
            $stats['skipped']++;
            printf("  skip line %d: no USERNAME/NIPT (%s)\n", $lineNo + 2, $name);
            continue;
        }
        $password = isset($colMap['PASSWORD']) ? trim((string) ($row[$colMap['PASSWORD']] ?? '')) : '';
        $comment = isset($colMap['KOMENTE TJERA']) ? trim((string) ($row[$colMap['KOMENTE TJERA']] ?? '')) : '';
        $seenNipts[$nipt] = true;

        // period: forced option, else the row's PERIUDHA column
        $period = null;
        if ($options['period']) {
            $p = $parsePeriod($options['period']);
            if (!$p) {
                $fail('--period must be YYYY-MM or MM-YYYY, got: ' . $options['period']);
            }
            $period = $findOrCreatePeriod($p['year'], $p['month']);
        } elseif (isset($colMap['PERIUDHA'])) {
            $p = $parsePeriod($row[$colMap['PERIUDHA']] ?? '');
            if ($p) {
                $period = $findOrCreatePeriod($p['year'], $p['month']);
            }
        }

        // upsert client by (tenant, nipt)
        $client = $clientRepo->findByNipt($tenant, $nipt);
        if (!$client) {
            $client = new Client();
            $client->setTenant($tenant)->setNipt($nipt)->setName($name ?: $nipt);
            $client->setUsername($nipt);
            if ($password !== '') {
                $client->setPassword($password);
            }
            if (!$options['dry-run']) {
                $em->persist($client);
                $em->flush(); // get an id for the row relation
            }
            $stats['clients_created']++;
        } else {
            $changed = false;
            if ($name !== '' && $client->getName() !== $name) {
                $client->setName($name);
                $changed = true;
            }
            if ($client->getUsername() !== $nipt) {
                $client->setUsername($nipt);
                $changed = true;
            }
            if ($password !== '' && $client->getPassword() !== $password) {
                $client->setPassword($password);
                $changed = true;
            }
            if ($changed) {
                $stats['clients_updated']++;
            }
        }
        if (!$options['dry-run']) {
            $em->flush();
        }

        // upsert the period row with statuses + comment
        if ($period) {
            // in dry-run new clients/periods are transient (no id / not managed) — skip the lookup
            $csp = (!$options['dry-run'] && $client->getId()) ? $rowRepo->findByClientAndPeriod($client->getId(), $period) : null;
            if (!$csp) {
                $csp = new ClientServicePeriod();
                $csp->setClient($client)->setPeriod($period);
                foreach ($svcIdx as $field => $idx) {
                    $csp->setStatus($field, $cellToStatus($row[$idx] ?? null));
                }
                if ($comment !== '') {
                    $csp->setComment($comment);
                }
                if (!$options['dry-run']) {
                    $em->persist($csp);
                }
                $stats['rows_created']++;
            } else {
                $changed = false;
                foreach ($svcIdx as $field => $idx) {
                    $status = $cellToStatus($row[$idx] ?? null);
                    if ($csp->getStatus($field) !== $status) {
                        $csp->setStatus($field, $status);
                        $changed = true;
                    }
                }
                if ($comment !== '' && $csp->getComment() !== $comment) {
                    $csp->setComment($comment);
                    $changed = true;
                }
                if ($changed) {
                    $stats['rows_updated']++;
                }
            }
        }
    }
}

if (!$options['dry-run']) {
    $em->flush();
}

// optional prune: delete tenant clients not present in the file
if ($options['prune']) {
    $all = $clientRepo->findAllByTenantOrdered($tenant);
    $pruned = 0;
    foreach ($all as $c) {
        if (!isset($seenNipts[$c->getNipt()])) {
            printf("  prune: %s (NIPT %s)\n", $c->getName(), $c->getNipt());
            if (!$options['dry-run']) {
                $em->remove($c); // cascades to client_service_period rows
            }
            $pruned++;
        }
    }
    if (!$options['dry-run']) {
        $em->flush();
    }
    $stats['pruned'] = $pruned;
}

printf(
    "Done. clients: %d created, %d updated | period rows: %d created, %d updated | skipped: %d%s\n",
    $stats['clients_created'],
    $stats['clients_updated'],
    $stats['rows_created'],
    $stats['rows_updated'],
    $stats['skipped'],
    isset($stats['pruned']) ? sprintf(' | pruned: %d', $stats['pruned']) : ''
);
exit(0);
