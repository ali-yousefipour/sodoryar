<?php

declare(strict_types=1);

/** Execute checks in separate processes: many standalone tests define the same helpers. */
function quality_run(string $name, array $command): int
{
    $log = '.quality-reports/'.preg_replace('/[^a-zA-Z0-9._-]/', '-', $name).'.log';
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "FAIL $name: could not start process\n");
        return 1;
    }
    fclose($pipes[0]);
    $status = proc_close($process);
    echo ($status === 0 ? 'PASS ' : 'FAIL ').$name." ($log)\n";
    if ($status !== 0) {
        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];
        echo implode("\n", array_slice($lines, -8))."\n";
    }
    return $status === 0 ? 0 : 1;
}

function quality_files(array $folders, string $extension): array
{
    $paths = [];
    foreach ($folders as $folder) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === $extension) {
                $paths[] = str_replace('\\', '/', $file->getPathname());
            }
        }
    }
    sort($paths);
    return $paths;
}

function quality_main(string $suite, array $arguments = []): int
{
    chdir(dirname(__DIR__));
    if (!is_dir('.quality-reports')) {
        mkdir('.quality-reports', 0700, true);
    }
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500) {
        fwrite(STDERR, "PHP 8.4.x required (composer.json).\n");
        return 1;
    }
    if ($arguments !== []) {
        fwrite(STDERR, "This command takes no arguments.\n");
        return 2;
    }
    $failures = 0;
    if ($suite === 'php') {
        $files = quality_files(['public', 'src', 'scripts', 'tests', 'integration'], 'php');
        $files = array_merge($files, ['.php-cs-fixer.dist.php'], glob('scripts/check-*') ?: [], glob('scripts/test-*') ?: []);
        foreach ($files as $file) {
            $failures += quality_run('syntax-'.$file, [PHP_BINARY, '-l', $file]);
        }
    } elseif ($suite === 'quality') {
        $failures += quality_main('php');
        foreach (quality_files(['public/assets'], 'js') as $file) {
            $failures += quality_run('syntax-'.$file, ['node', '--check', $file]);
        }
        foreach (glob('tests/*.php') ?: [] as $test) {
            $failures += quality_run(basename($test, '.php'), [PHP_BINARY, $test]);
        }
        $commands = [
            'phpstan' => [PHP_BINARY, 'tools/quality/vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=table', '--memory-limit=512M'],
            'php-cs-fixer' => [PHP_BINARY, 'tools/quality/vendor/bin/php-cs-fixer', 'fix', '--dry-run', '--diff', '--allow-risky=no'],
            'eslint' => ['node', 'node_modules/eslint/bin/eslint.js', 'public/assets/*.js', 'eslint.config.mjs'],
            'prettier' => ['node', 'node_modules/prettier/bin/prettier.cjs', '--check', 'package.json', 'eslint.config.mjs', '.prettierrc.json', '.github/workflows/development-quality.yml'],
            'skills' => [getenv('SODORYAR_PYTHON') ?: 'python', 'scripts/validate-skills.py'],
            'sql' => [getenv('SODORYAR_PYTHON') ?: 'python', '-m', 'sqlfluff', 'lint', 'database', 'scripts/audit-financial-integrity.sql', '--disable-progress-bar'],
            'development-tools' => [getenv('SODORYAR_PYTHON') ?: 'python', 'tests/development-tools.py'],
        ];
        foreach ($commands as $name => $command) {
            $failures += quality_run($name, $command);
        }
        $failures += quality_main('deployment');
    } elseif ($suite === 'deployment') {
        $failures += quality_run('deployment-scope', [getenv('SODORYAR_PYTHON') ?: 'python', 'scripts/deployment-scope.py', '--check']);
        $failures += quality_run('deploy-ownership-contract', [PHP_BINARY, 'tests/deploy-ownership-contract.php']);
    } else {
        $patterns = match ($suite) {
            'payments' => ['invoice-payment*', 'invoice-edit-void*', 'invoice_void*', 'bill-deletion*', 'cashbox-void*', 'financial-nonce*', 'expense-money*', 'expense-workflow*', 'money-large*', 'commission-money*'],
            'invoice' => ['invoice-*', 'invoice_void*', 'print-*', 'financial-reference*', 'locale-formatting*'],
            'branches' => ['branch*', 'shared_driver*', 'driver-lookup*', 'tenant-security*', 'security-document*', 'operator-permission*', '*session*', 'auth-csrf*', 'iam-access*', 'report-tenant*', 'invoice-history*'],
            default => [],
        };
        if ($patterns === []) {
            fwrite(STDERR, "Unknown suite: $suite\n");
            return 2;
        }
        $tests = [];
        foreach ($patterns as $pattern) {
            $tests = array_merge($tests, glob('tests/'.$pattern.'.php') ?: []);
        }
        foreach (array_unique($tests) as $test) {
            $failures += quality_run(basename($test, '.php'), [PHP_BINARY, $test]);
        }
    }
    echo "$suite: ".($failures === 0 ? 'passed' : "$failures check(s) failed")."\n";
    return $failures === 0 ? 0 : 1;
}
