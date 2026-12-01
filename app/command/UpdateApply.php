<?php

namespace app\command;

use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use Throwable;
use ZipArchive;

class UpdateApply extends Command
{
    protected string $root = '';
    protected string $runtime = '';
    protected string $jobId = '';
    protected string $jobDir = '';
    protected array $job = [];
    protected array $status = [];
    protected array $maintenancePrev = [];
    protected bool $maintenanceSaved = false;
    protected bool $applied = false;
    protected array $addedFiles = [];
    protected array $addedDirs = [];
    protected string $backupPath = '';
    protected string $packagePath = '';
    protected string $stagingRoot = '';

    protected function configure()
    {
        $this->setName('update:apply')
            ->addOption('job', null, Option::VALUE_REQUIRED, '升级任务编号')
            ->addOption('package', null, Option::VALUE_OPTIONAL, '本地安装包路径（仅用于离线测试）')
            ->setDescription('下载并安装 Northmu Docs 新版本');
    }

    protected function execute(Input $input, Output $output)
    {
        $jobId = trim((string) $input->getOption('job'));
        if (!preg_match('/^\d{14}-[a-f0-9]{8}$/', $jobId)) {
            $output->error('任务编号不正确');
            return 1;
        }

        $this->root = rtrim(root_path(), '/\\');
        $this->runtime = rtrim(runtime_path(), '/\\');
        $this->jobId = $jobId;
        $this->jobDir = $this->runtime . '/update/' . $jobId;

        $jobFile = $this->jobDir . '/job.json';
        if (!is_file($jobFile)) {
            $output->error('升级任务不存在：' . $jobId);
            return 1;
        }

        $job = json_decode((string) file_get_contents($jobFile), true);
        if (!is_array($job)) {
            $output->error('升级任务数据损坏');
            return 1;
        }
        $this->job = $job;
        $this->status = $this->loadStatus();

        if (!empty($this->status['finished'])) {
            $output->writeln('该任务已结束，无需重复执行');
            return 0;
        }

        $packageOption = trim((string) $input->getOption('package'));
        $lockFile = $this->runtime . '/update/apply.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            $this->status['finished'] = true;
            $this->status['success'] = false;
            $this->status['stage'] = 'failed';
            $this->status['message'] = '升级失败';
            $this->status['error'] = '无法创建升级锁文件，请检查 runtime/update 目录权限';
            $this->status['percent'] = 100;
            $this->writeStatus();
            $output->error($this->status['error']);
            return 1;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $output->error('已有升级进程正在执行');
            return 1;
        }

        try {
            $this->runApply($packageOption);
            $output->writeln('升级完成：v' . ($this->status['from'] ?? '') . ' → v' . ($this->status['version'] ?? ''));
            return 0;
        } catch (Throwable $e) {
            $this->handleFailure($e);
            $output->error('升级失败：' . $e->getMessage());
            return 1;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function runApply(string $localPackage): void
    {
        $this->statusWrite('precheck', '检查升级条件…', 5);

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('服务器未启用 zip 扩展');
        }
        if (!is_writable($this->root)) {
            throw new RuntimeException('项目根目录不可写');
        }

        $from = app_version();
        if (!empty($this->job['from']) && (string) $this->job['from'] !== $from) {
            throw new RuntimeException('当前程序版本已变化（v' . $from . '），请重新检测后升级');
        }
        $version = trim((string) ($this->job['version'] ?? ''));
        if (!preg_match('/^\d+(?:\.\d+)*$/', $version)) {
            throw new RuntimeException('升级版本号不正确');
        }
        if (!version_compare($version, $from, '>')) {
            throw new RuntimeException('目标版本不高于当前版本');
        }

        $this->status['from'] = $from;
        $this->status['version'] = $version;

        if ($localPackage !== '') {
            if (!is_file($localPackage)) {
                throw new RuntimeException('本地安装包不存在');
            }
            $this->packagePath = $this->jobDir . '/package.zip';
            if (realpath($localPackage) !== realpath($this->packagePath)) {
                if (!@copy($localPackage, $this->packagePath)) {
                    throw new RuntimeException('无法复制本地安装包');
                }
            }
            $this->statusWrite('download', '使用本地安装包', 55);
        } else {
            $this->packagePath = $this->jobDir . '/package.zip';
            $this->checkDiskSpace();
            $this->download();
        }

        $this->statusWrite('verify', '校验安装包…', 58);
        $this->verifyPackage($version, $from);

        $this->statusWrite('backup', '备份当前代码…', 66);
        $this->createBackup();

        $this->enableMaintenance($version);
        $this->applyFiles();

        $this->statusWrite('cleanup', '清理缓存…', 96);
        $this->clearCaches();
        $this->removeDir($this->jobDir . '/staging');
        if (is_file($this->packagePath)) {
            @unlink($this->packagePath);
        }

        try {
            $this->restoreMaintenance();
        } catch (Throwable $restoreError) {
            // 维护模式最长 30 分钟后自动失效，不阻断已完成的升级
            $this->status['maintenance_error'] = $restoreError->getMessage();
        }

        $this->status['finished'] = true;
        $this->status['success'] = true;
        $this->status['stage'] = 'done';
        $this->status['message'] = '升级完成，页面将自动刷新';
        $this->status['percent'] = 100;
        $this->writeStatus();

        try {
            audit_log('update', 'apply_done', '自动升级完成：v' . $from . ' → v' . $version);
        } catch (Throwable $e) {
        }
    }

    protected function download(): void
    {
        $url = (string) ($this->job['download_url'] ?? '');
        if (!preg_match('#^https://#i', $url)) {
            throw new RuntimeException('安装包地址不是 HTTPS 链接');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowedHost = false;
        foreach (['gitee.com', 'github.com'] as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                $allowedHost = true;
                break;
            }
        }
        if (!$allowedHost) {
            throw new RuntimeException('安装包来源不在允许范围内');
        }

        $fp = @fopen($this->packagePath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('无法创建安装包临时文件');
        }

        $maxBytes = 500 * 1024 * 1024;
        $lastReport = 0.0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 600,
            CURLOPT_USERAGENT      => 'NorthmuDocs/' . app_version(),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOPROGRESS     => false,
            CURLOPT_PROGRESSFUNCTION => function ($resource, $downloadSize, $downloaded) use ($maxBytes, &$lastReport) {
                if ($downloaded > $maxBytes) {
                    return 1;
                }
                $now = microtime(true);
                if ($now - $lastReport >= 1.0 || ($downloadSize > 0 && $downloaded >= $downloadSize)) {
                    $lastReport = $now;
                    $percent = $downloadSize > 0
                        ? 15 + (int) floor(min(1, $downloaded / $downloadSize) * 40)
                        : 30;
                    $message = $downloadSize > 0
                        ? sprintf('正在下载安装包… %s / %s', $this->formatBytes($downloaded), $this->formatBytes($downloadSize))
                        : '正在下载安装包… ' . $this->formatBytes($downloaded);
                    $this->statusWrite('download', $message, $percent);
                }
                return 0;
            },
        ]);

        $caFile = $this->root . '/extend/certs/cacert.pem';
        if (!is_file($caFile)) {
            $iniCa = (string) ini_get('curl.cainfo');
            $caFile = $iniCa !== '' && is_file($iniCa) ? $iniCa : '';
        }
        if ($caFile !== '') {
            curl_setopt($ch, CURLOPT_CAINFO, $caFile);
        }

        $ok = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($ok === false) {
            @unlink($this->packagePath);
            throw new RuntimeException('下载安装包失败：' . ($error !== '' ? $error : '网络错误'));
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            @unlink($this->packagePath);
            throw new RuntimeException('下载安装包失败：HTTP ' . $httpStatus);
        }

        $size = (int) @filesize($this->packagePath);
        if ($size <= 0) {
            @unlink($this->packagePath);
            throw new RuntimeException('下载的安装包为空');
        }
        if ($size > $maxBytes) {
            @unlink($this->packagePath);
            throw new RuntimeException('安装包体积超过限制');
        }

        $this->statusWrite('download', '安装包下载完成', 55);
    }

    protected function verifyPackage(string $expectedVersion, string $fromVersion): void
    {
        if (!is_file($this->packagePath)) {
            throw new RuntimeException('安装包文件不存在');
        }

        $expectedSha = strtolower(trim((string) ($this->job['sha256'] ?? '')));
        if ($expectedSha !== '') {
            $actual = hash_file('sha256', $this->packagePath);
            if (!is_string($actual) || !hash_equals($expectedSha, strtolower($actual))) {
                throw new RuntimeException('安装包 SHA-256 校验失败');
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($this->packagePath) !== true) {
            throw new RuntimeException('安装包不是有效的 ZIP 文件');
        }

        $hasVersionFile = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $raw = (string) $zip->getNameIndex($i);
            $name = str_replace('\\', '/', $raw);
            if ($name === '' || str_contains($name, "\0")) {
                continue;
            }
            if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) || preg_match('#(^|/)\.\.(/|$)#', $name)) {
                $zip->close();
                throw new RuntimeException('安装包包含非法路径');
            }
            if (!str_starts_with($name, 'Northmu_Docs/')) {
                $zip->close();
                throw new RuntimeException('安装包目录结构不正确（缺少 Northmu_Docs/ 根目录）');
            }
            if ($name === 'Northmu_Docs/app/common.php') {
                $hasVersionFile = true;
            }
        }

        if (!$hasVersionFile) {
            $zip->close();
            throw new RuntimeException('安装包缺少 app/common.php');
        }
        $zip->close();

        $this->statusWrite('verify', '校验安装包版本…', 60);
        $this->extractPackage();
        $this->stagingRoot = $this->jobDir . '/staging/Northmu_Docs';

        $common = @file_get_contents($this->stagingRoot . '/app/common.php');
        if ($common === false) {
            throw new RuntimeException('无法读取安装包内的版本信息');
        }
        if (!preg_match('/function\s+app_version\s*\([^)]*\)\s*(?::[^{]+)?\{.*?return\s*[\'"]([^\'"]+)[\'"]/s', $common, $matches)) {
            throw new RuntimeException('安装包版本信息格式不正确');
        }

        $packageVersion = ltrim(trim($matches[1]), 'vV');
        if (!version_compare($packageVersion, $expectedVersion, '=')) {
            throw new RuntimeException('安装包版本与发行版不一致（包内 v' . $packageVersion . '，期望 v' . $expectedVersion . '）');
        }
        if (!version_compare($packageVersion, $fromVersion, '>')) {
            throw new RuntimeException('安装包版本不高于当前版本');
        }

        $this->statusWrite('verify', '安装包校验通过：v' . $packageVersion, 62);
    }

    protected function extractPackage(): void
    {
        if (is_dir($this->jobDir . '/staging')) {
            $this->removeDir($this->jobDir . '/staging');
        }
        if (!@mkdir($this->jobDir . '/staging', 0755, true)) {
            throw new RuntimeException('无法创建解压目录');
        }

        $zip = new ZipArchive();
        if ($zip->open($this->packagePath) !== true) {
            throw new RuntimeException('安装包不是有效的 ZIP 文件');
        }
        $ok = $zip->extractTo($this->jobDir . '/staging');
        $zip->close();
        if (!$ok) {
            throw new RuntimeException('安装包解压失败');
        }
        $this->stagingRoot = $this->jobDir . '/staging/Northmu_Docs';
        if (!is_dir($this->stagingRoot)) {
            throw new RuntimeException('安装包目录结构不正确');
        }
    }

    protected function createBackup(): void
    {
        $backupDir = $this->root . '/data/backups';
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
            throw new RuntimeException('无法创建备份目录 data/backups');
        }

        $name = 'code-before-v' . (string) ($this->status['from'] ?? '') . '-to-v'
            . (string) ($this->status['version'] ?? '') . '-' . date('Ymd-His') . '.zip';
        $path = $backupDir . '/' . $name;

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建代码备份');
        }
        $zip->addEmptyDir('Northmu_Docs');
        $this->addToBackup($this->root, '', $zip);
        $zip->close();

        if (!is_file($path) || filesize($path) <= 0) {
            throw new RuntimeException('代码备份文件为空');
        }

        $this->backupPath = $path;
        $this->status['backup'] = 'data/backups/' . $name;
        $this->statusWrite('backup', '已备份当前代码到 data/backups/' . $name, 72);
    }

    protected function addToBackup(string $base, string $prefix, ZipArchive $zip): void
    {
        $iterator = new \FilesystemIterator($base, \FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $item) {
            $name = $item->getFilename();
            $rel = $prefix === '' ? $name : $prefix . '/' . $name;
            if ($this->isProtectedPath($rel)) {
                continue;
            }
            if ($item->isLink()) {
                continue;
            }
            if ($item->isDir()) {
                $zip->addEmptyDir('Northmu_Docs/' . $rel);
                $this->addToBackup($item->getPathname(), $rel, $zip);
                continue;
            }
            $zip->addFile($item->getPathname(), 'Northmu_Docs/' . $rel);
        }
    }

    protected function applyFiles(): void
    {
        if (!is_dir($this->stagingRoot)) {
            throw new RuntimeException('暂存目录不存在');
        }

        $plan = [];
        $added = [];
        $dirs = [];
        $addedDirs = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->stagingRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $full = $item->getPathname();
            $rel = str_replace('\\', '/', substr($full, strlen($this->stagingRoot) + 1));
            if ($rel === '' || $this->isProtectedPath($rel)) {
                continue;
            }
            if ($item->isDir()) {
                $dirs[] = $rel;
                if (!is_dir($this->root . '/' . $rel)) {
                    $addedDirs[] = $rel;
                }
                continue;
            }
            $plan[] = $rel;
            if (!is_file($this->root . '/' . $rel)) {
                $added[] = $rel;
            }
        }

        $this->addedFiles = $added;
        $this->addedDirs = $addedDirs;
        $encoded = json_encode(['files' => $added, 'dirs' => $addedDirs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($encoded !== false) {
            @file_put_contents($this->jobDir . '/added.json', $encoded, LOCK_EX);
        }

        $this->status['files'] = count($plan);
        $this->statusWrite('apply', '正在写入新版本文件…', 85);

        $this->applied = true;
        $total = count($plan);
        $done = 0;

        foreach ($dirs as $dir) {
            $this->ensureDir($this->root . '/' . $dir);
        }
        foreach ($plan as $rel) {
            $target = $this->root . '/' . $rel;
            $this->ensureDir(dirname($target));
            if (!@copy($this->stagingRoot . '/' . $rel, $target)) {
                throw new RuntimeException('无法写入文件：' . $rel);
            }
            $done++;
            if ($done % 40 === 0 || $done === $total) {
                $percent = 85 + (int) floor(($done / max(1, $total)) * 10);
                $this->statusWrite('apply', sprintf('正在写入新版本文件… %d/%d', $done, $total), $percent);
            }
        }
    }

    protected function clearCaches(): void
    {
        cache_forget('site:settings', 'update:latest-release');

        $cacheDir = $this->runtime . '/cache';
        if (is_dir($cacheDir)) {
            $this->removeContents($cacheDir);
        }
    }

    protected function enableMaintenance(string $version): void
    {
        $enabled = (string) sys_setting('maintenance_enabled', '0');
        $reason = (string) sys_setting('maintenance_reason', '');
        $until = (string) sys_setting('maintenance_until', '');
        $template = (string) sys_setting('maintenance_template', 'macos');

        if ($enabled === '1' && str_starts_with($reason, '站点正在自动升级')) {
            $enabled = '0';
            $reason = '';
            $until = '';
        }

        $this->maintenancePrev = [
            'maintenance_enabled' => $enabled,
            'maintenance_reason'  => $reason,
            'maintenance_until'   => $until,
            'maintenance_template' => $template,
        ];
        $encoded = json_encode($this->maintenancePrev, JSON_UNESCAPED_UNICODE);
        if ($encoded !== false) {
            @file_put_contents($this->jobDir . '/maintenance.json', $encoded, LOCK_EX);
        }

        save_setting('maintenance_enabled', '1');
        save_setting('maintenance_reason', '站点正在自动升级到 v' . $version . '，完成后会自动恢复');
        save_setting('maintenance_until', date('Y-m-d H:i:s', time() + 1800));
        cache_forget('site:settings');
        $this->maintenanceSaved = true;

        $this->statusWrite('maintenance', '已开启维护模式，开始写入新版本文件', 84);
    }

    protected function restoreMaintenance(): void
    {
        if (!$this->maintenanceSaved) {
            return;
        }
        foreach ($this->maintenancePrev as $name => $value) {
            save_setting($name, (string) $value);
        }
        cache_forget('site:settings');
        $this->maintenanceSaved = false;
    }

    protected function handleFailure(Throwable $e): void
    {
        $message = $e->getMessage();

        if ($this->applied) {
            try {
                $this->rollback();
                $this->status['rolled_back'] = true;
            } catch (Throwable $rollbackError) {
                $this->status['rolled_back'] = false;
                $message .= '；自动回滚失败：' . $rollbackError->getMessage();
            }
        }

        try {
            $this->restoreMaintenance();
        } catch (Throwable $restoreError) {
            $message .= '；维护模式恢复失败：' . $restoreError->getMessage();
        }

        try {
            $this->clearCaches();
        } catch (Throwable $cacheError) {
        }

        $this->status['finished'] = true;
        $this->status['success'] = false;
        $this->status['stage'] = 'failed';
        $this->status['message'] = '升级失败';
        $this->status['error'] = $message;
        $this->status['percent'] = 100;
        if ($this->backupPath !== '') {
            $this->status['backup'] = 'data/backups/' . basename($this->backupPath);
        }
        $this->writeStatus();

        try {
            audit_log('update', 'apply_failed', mb_substr($message, 0, 500));
        } catch (Throwable $logError) {
        }
    }

    protected function rollback(): void
    {
        if ($this->backupPath === '' || !is_file($this->backupPath)) {
            throw new RuntimeException('未找到代码备份，无法自动回滚');
        }

        $this->statusWrite('rollback', '升级失败，正在回滚到升级前版本…', 92);

        $restoreDir = $this->jobDir . '/rollback';
        if (is_dir($restoreDir)) {
            $this->removeDir($restoreDir);
        }
        if (!@mkdir($restoreDir, 0755, true)) {
            throw new RuntimeException('无法创建回滚目录');
        }

        $zip = new ZipArchive();
        if ($zip->open($this->backupPath) !== true) {
            throw new RuntimeException('无法打开代码备份');
        }
        $ok = $zip->extractTo($restoreDir);
        $zip->close();
        if (!$ok) {
            throw new RuntimeException('代码备份解压失败');
        }

        $srcRoot = $restoreDir . '/Northmu_Docs';
        if (!is_dir($srcRoot)) {
            throw new RuntimeException('代码备份目录结构不正确');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $full = $item->getPathname();
            $rel = str_replace('\\', '/', substr($full, strlen($srcRoot) + 1));
            if ($rel === '' || $this->isProtectedPath($rel)) {
                continue;
            }
            $target = $this->root . '/' . $rel;
            if ($item->isDir()) {
                $this->ensureDir($target);
                continue;
            }
            $this->ensureDir(dirname($target));
            if (!@copy($full, $target)) {
                throw new RuntimeException('回滚写入失败：' . $rel);
            }
        }

        foreach (array_reverse($this->addedFiles) as $rel) {
            if (is_file($this->root . '/' . $rel)) {
                @unlink($this->root . '/' . $rel);
            }
        }
        foreach (array_reverse($this->addedDirs) as $rel) {
            if (is_dir($this->root . '/' . $rel)) {
                @rmdir($this->root . '/' . $rel);
            }
        }

        $this->removeDir($restoreDir);
        $this->clearCaches();
    }

    protected function isProtectedPath(string $rel): bool
    {
        $rel = str_replace('\\', '/', $rel);
        $protected = [
            'data',
            'runtime',
            'public/uploads',
            '.git',
            'dist',
            '.devtools',
            '.assets_src',
        ];
        foreach ($protected as $prefix) {
            if ($rel === $prefix || str_starts_with($rel, $prefix . '/')) {
                return true;
            }
        }
        return $rel === '.env' || $rel === '设计简介.md';
    }

    protected function checkDiskSpace(): void
    {
        $free = @disk_free_space($this->jobDir);
        if ($free === false) {
            return;
        }
        $download = max(0, (int) ($this->job['download_size'] ?? 0));
        $needed = $download * 2 + 200 * 1024 * 1024;
        if ($free < $needed) {
            throw new RuntimeException('磁盘剩余空间不足（需要约 ' . $this->formatBytes($needed) . '）');
        }
    }

    protected function loadStatus(): array
    {
        $file = $this->jobDir . '/status.json';
        $status = [];
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $status = $decoded;
            }
        }
        $defaults = [
            'job'        => $this->jobId,
            'from'       => (string) ($this->job['from'] ?? ''),
            'version'    => (string) ($this->job['version'] ?? ''),
            'stage'      => 'queued',
            'message'    => '等待升级进程启动',
            'percent'    => 2,
            'finished'   => false,
            'success'    => null,
            'error'      => '',
            'started_at' => date('Y-m-d H:i:s'),
            'updated_ts' => time(),
        ];
        return $status + $defaults;
    }

    protected function statusWrite(string $stage, string $message, int $percent): void
    {
        $this->status['stage'] = $stage;
        $this->status['message'] = $message;
        $this->status['percent'] = max(0, min(99, $percent));
        $this->writeStatus();
    }

    protected function writeStatus(): void
    {
        $this->status['updated_ts'] = time();
        $json = json_encode($this->status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return;
        }
        $tmp = $this->jobDir . '/status.json.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $this->jobDir . '/status.json');
        }
    }

    protected function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建目录：' . $dir);
        }
    }

    protected function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $this->removeContents($dir);
        @rmdir($dir);
    }

    protected function removeContents(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                @unlink($item->getPathname());
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return number_format($bytes / 1048576, 1) . ' MB';
    }
}
