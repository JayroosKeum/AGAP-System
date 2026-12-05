<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../services/DatabaseSecurityEventService.php';

try {
    $options = getopt('', ['file::']);
    $file = trim((string) ($options['file'] ?? ''));
    $handle = $file !== '' ? @fopen($file, 'rb') : fopen('php://stdin', 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Unable to open the database audit event input.');
    }

    $service = new DatabaseSecurityEventService();
    $accepted = 0;
    $duplicates = 0;
    $rejected = 0;
    $lineNumber = 0;
    while (($line = fgets($handle)) !== false) {
        $lineNumber++;
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        try {
            $event = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($event) || (($event['result'] ?? 'blocked') !== 'blocked')) {
                throw new InvalidArgumentException('Only blocked event objects are accepted.');
            }
            if ($service->record($event)) {
                $accepted++;
            } else {
                $duplicates++;
            }
        } catch (Throwable $e) {
            $rejected++;
            fwrite(STDERR, "Rejected input line {$lineNumber}: {$e->getMessage()}\n");
        }
    }
    if ($file !== '') {
        fclose($handle);
    }

    fwrite(STDOUT, "Database security events collected: {$accepted}; duplicates: {$duplicates}; rejected: {$rejected}.\n");
    exit($rejected > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database security event collection failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
