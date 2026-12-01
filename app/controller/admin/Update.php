<?php

namespace app\controller\admin;

use app\support\ReleaseFeed;
use think\facade\Db;
use think\facade\View;

class Update extends Base
{
    public function index()
    {
        $settings = [];
        foreach (Db::name('settings')->select() as $row) {
            $settings[$row['name']] = $row['value'];
        }

        $ready = $this->autoUpdateStatus();
        $updateDir = rtrim(runtime_path(), '/\\') . '/update';
        $updateDirReady = is_dir($updateDir) ? is_writable($updateDir) : is_writable(dirname($updateDir));

        $view = $this->viewData('检测更新', '检查 Gitee / GitHub 发行版，一键下载并安装新版本', 'update') + [
            'currentVersion' => app_version(),
            'skippedVersion' => (string) ($settings['update_skipped_version'] ?? ''),
            'githubUrl'      => 'https://github.com/' . ReleaseFeed::GITHUB_REPO . '/releases',
            'giteeUrl'       => 'https://gitee.com/' . ReleaseFeed::GITEE_REPO . '/releases',
            'autoUpdate'     => $ready,
            'updateDir'      => 'runtime/update/',
            'updateDirReady' => $updateDirReady,
            'backupDir'      => 'data/backups/',
            'diskFree'       => $this->formatBytes((float) @disk_free_space(root_path())),
        ];
        $view['extraScripts'] = '<script>window.NM_AUTO_UPDATE = '
            . json_encode($ready, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . ';</script><script src="/static/js/admin-update.js"></script>';

        return View::fetch('/update', $view);
    }

    public function check()
    {
        $force = (int) $this->request->get('force', 0) === 1;
        $current = app_version();

        if ($force) {
            cache_forget(ReleaseFeed::CACHE_KEY);
        }

        $feed = ReleaseFeed::latestWithMeta($force);
        $release = $feed['release'];

        if (!is_array($release) || empty($release['latest'])) {
            $reason = $feed['errors'] ? implode('；', $feed['errors']) : 'Gitee 与 GitHub 均无法访问，请检查服务器网络后重试';
            return $this->fail('检测更新失败：' . $reason);
        }

        $latest = (string) $release['latest'];
        $skippedVersion = (string) sys_setting('update_skipped_version', '');

        $data = $release + [
            'current'         => $current,
            'has_update'      => version_compare($latest, $current, '>'),
            'skipped'         => $skippedVersion !== '' && version_compare($skippedVersion, $latest, '='),
            'skipped_version' => $skippedVersion,
            'fallback_reason' => $feed['fallback_reason'],
            'auto_update'     => $this->autoUpdateStatus(),
            'active_job'      => $this->activeJob(),
            'checked_at'      => date('Y-m-d H:i:s'),
        ];
        $data['source_label'] = $data['source'] === 'github' ? 'GitHub' : 'Gitee';

        return $this->ok('检测完成', $data);
    }

    public function skip()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请求方式不正确');
        }

        $version = trim((string) $this->request->post('version', ''));
        if ($version === '' || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,39}$/', $version)) {
            return $this->fail('版本号格式不正确');
        }

        save_setting('update_skipped_version', $version);
        cache_forget('site:settings');
        audit_log('update', 'skip', '跳过版本 ' . $version);

        return $this->ok('已跳过 ' . $version . '，后续新版本仍会正常提示');
    }

    public function apply()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请求方式不正确');
        }

        $feed = ReleaseFeed::latestWithMeta(true);
        $release = $feed['release'];
        if (!is_array($release) || empty($release['latest'])) {
            $reason = $feed['errors'] ? implode('；', $feed['errors']) : 'Gitee 与 GitHub 均无法获取发行版';
            return $this->fail('无法开始升级：' . $reason);
        }

        $current = app_version();
        $latest = (string) $release['latest'];
        if (!version_compare($latest, $current, '>')) {
            return $this->fail('当前已是最新版本 v' . $current);
        }
        if (empty($release['download_url'])) {
            return $this->fail('最新发行版未提供安装包，请使用手动下载');
        }
        if (!ReleaseFeed::isAllowedDownloadHost((string) $release['download_url'])) {
            return $this->fail('安装包来源不在允许范围内，请使用手动下载');
        }

        $ready = $this->autoUpdateStatus();
        if (!$ready['ok']) {
            return $this->fail('服务器未满足自动升级条件：' . $ready['reason']);
        }

        $base = rtrim(runtime_path(), '/\\') . '/update';
        if (!is_dir($base) && !@mkdir($base, 0755, true) && !is_dir($base)) {
            return $this->fail('无法创建升级任务目录，请检查 runtime 目录权限');
        }

        $lock = @fopen($base . '/web.lock', 'c');
        if ($lock === false) {
            return $this->fail('无法创建升级锁文件，请检查 runtime/update 目录权限');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return $this->fail('已有升级任务正在处理，请稍后再试');
        }

        try {
            return $this->createUpdateJob($release, $current, $base);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function createUpdateJob(array $release, string $current, string $base)
    {
        $latest = (string) $release['latest'];

        $active = $this->activeJob();
        if ($active && empty($active['finished'])) {
            $activeTs = (int) ($active['updated_ts'] ?? 0);
            if ($activeTs === 0 || $activeTs > time() - 1800) {
                return $this->fail('已有升级任务正在进行，请等待完成后再试');
            }
        }

        $jobId = date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $jobDir = $base . '/' . $jobId;
        if (!@mkdir($jobDir, 0755, true)) {
            return $this->fail('无法创建升级任务目录，请检查 runtime 目录权限');
        }

        $phpCli = $this->phpCliBinary();
        if ($phpCli === '') {
            return $this->fail('未找到可执行的 PHP CLI，无法在后台完成升级');
        }

        $job = [
            'job'           => $jobId,
            'from'          => $current,
            'version'       => $latest,
            'tag'           => (string) ($release['tag'] ?? ''),
            'source'        => (string) ($release['source'] ?? ''),
            'download_url'  => (string) $release['download_url'],
            'download_name' => (string) ($release['download_name'] ?? ''),
            'download_size' => (int) ($release['download_size'] ?? 0),
            'sha256'        => (string) ($release['sha256'] ?? ''),
            'created_at'    => date('c'),
        ];
        $jobJson = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($jobJson === false || file_put_contents($jobDir . '/job.json', $jobJson, LOCK_EX) === false) {
            return $this->fail('写入升级任务失败，请检查 runtime 目录权限');
        }

        $now = time();
        $status = [
            'job'        => $jobId,
            'from'       => $current,
            'version'    => $latest,
            'stage'      => 'queued',
            'message'    => '升级任务已排队，等待后台进程启动',
            'percent'    => 2,
            'finished'   => false,
            'success'    => null,
            'error'      => '',
            'started_at' => date('Y-m-d H:i:s'),
            'updated_ts' => $now,
        ];
        $this->writeJson($jobDir . '/status.json', $status);
        $this->writeJson($base . '/active.json', ['job' => $jobId, 'started_at' => $now]);

        $log = $jobDir . '/worker.log';
        $spawned = $this->spawnWorker($phpCli, $jobId, $log);
        if (!$spawned) {
            $status['stage'] = 'failed';
            $status['message'] = '后台升级进程启动失败';
            $status['finished'] = true;
            $status['success'] = false;
            $status['error'] = '无法启动 PHP CLI 后台进程，请检查 exec 权限或使用手动下载';
            $status['updated_ts'] = time();
            $this->writeJson($jobDir . '/status.json', $status);
            return $this->fail($status['error']);
        }

        audit_log('update', 'apply', '开始自动升级：v' . $current . ' → v' . $latest);
        cache_forget('site:settings');

        return $this->ok('升级任务已启动', [
            'job'     => $jobId,
            'version' => $latest,
            'from'    => $current,
            'status'  => $status,
        ]);
    }

    public function progress()
    {
        $job = trim((string) $this->request->get('job', ''));
        if ($job === '') {
            $active = $this->activeJob();
            if ($active) {
                return $this->ok('', $active);
            }
            return $this->ok('', [
                'job'      => '',
                'stage'    => 'idle',
                'message'  => '',
                'percent'  => 0,
                'finished' => true,
                'success'  => null,
                'error'    => '',
            ]);
        }

        if (!preg_match('/^\d{14}-[a-f0-9]{8}$/', $job)) {
            return $this->fail('任务编号不正确');
        }

        $file = rtrim(runtime_path(), '/\\') . '/update/' . $job . '/status.json';
        if (!is_file($file)) {
            return $this->fail('升级任务不存在或已清理');
        }

        $status = json_decode((string) file_get_contents($file), true);
        if (!is_array($status)) {
            return $this->fail('升级任务状态损坏');
        }
        if (empty($status['finished']) && (int) ($status['updated_ts'] ?? 0) < time() - 1200) {
            $status['stale'] = true;
        }

        return $this->ok('', $status);
    }

    public function finalize()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请求方式不正确');
        }

        $reset = false;
        if (function_exists('opcache_reset') && !$this->functionDisabled('opcache_reset')) {
            $reset = @opcache_reset();
        }
        clearstatcache(true);

        return $this->ok($reset ? '已重置 PHP 缓存' : '已刷新文件状态缓存');
    }

    protected function autoUpdateStatus(): array
    {
        $reasons = [];
        if (!class_exists('ZipArchive')) {
            $reasons[] = '未启用 zip 扩展';
        }
        if (!function_exists('curl_init')) {
            $reasons[] = '未启用 curl 扩展';
        }
        if (!$this->execAvailable()) {
            $reasons[] = 'PHP 未开启 exec（请从 disable_functions 中移除）';
        }
        if ($this->phpCliBinary() === '') {
            $reasons[] = '未找到 PHP CLI 可执行文件';
        }

        $root = rtrim(root_path(), '/\\');
        if (!is_writable($root)) {
            $reasons[] = '项目根目录不可写';
        }
        foreach (['app', 'config', 'route', 'view', 'public', 'vendor'] as $dir) {
            $path = $root . '/' . $dir;
            if (!is_dir($path) || !is_writable($path)) {
                $reasons[] = '目录不可写：' . $dir;
            }
        }

        return ['ok' => !$reasons, 'reason' => implode('；', $reasons)];
    }

    protected function execAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_filter(array_map('trim', explode(',', strtolower((string) ini_get('disable_functions')))));
        return !in_array('exec', $disabled, true);
    }

    protected function functionDisabled(string $name): bool
    {
        $disabled = array_filter(array_map('trim', explode(',', strtolower((string) ini_get('disable_functions')))));
        return in_array(strtolower($name), $disabled, true);
    }

    protected function phpCliBinary(): string
    {
        $candidates = [];
        if (preg_match('/(^|[\/\\\\])php(\.exe)?$/i', PHP_BINARY)) {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';

        foreach (array_unique($candidates) as $candidate) {
            if ($candidate !== '' && @is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    protected function spawnWorker(string $phpCli, string $jobId, string $log): bool
    {
        $root = rtrim(root_path(), '/\\');
        if (DIRECTORY_SEPARATOR === '\\') {
            if (!function_exists('popen')) {
                return false;
            }
            $cmd = 'start /B "" ' . escapeshellarg($phpCli) . ' ' . escapeshellarg($root . '/think')
                . ' update:apply --job=' . escapeshellarg($jobId)
                . ' >> ' . escapeshellarg($log) . ' 2>&1';
            $handle = @popen($cmd, 'r');
            if ($handle === false) {
                return false;
            }
            pclose($handle);
            return true;
        }

        $cmd = 'cd ' . escapeshellarg($root) . ' && nohup ' . escapeshellarg($phpCli) . ' think update:apply --job='
            . escapeshellarg($jobId) . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
        if (function_exists('exec')) {
            $out = [];
            $code = 0;
            @exec($cmd, $out, $code);
            return $code === 0;
        }
        if (function_exists('shell_exec')) {
            @shell_exec($cmd);
            return true;
        }
        return false;
    }

    protected function activeJob(): ?array
    {
        $base = rtrim(runtime_path(), '/\\') . '/update';
        $activeFile = $base . '/active.json';
        if (!is_file($activeFile)) {
            return null;
        }
        $active = json_decode((string) @file_get_contents($activeFile), true);
        $job = is_array($active) ? (string) ($active['job'] ?? '') : '';
        if (!preg_match('/^\d{14}-[a-f0-9]{8}$/', $job)) {
            return null;
        }

        $file = $base . '/' . $job . '/status.json';
        if (!is_file($file)) {
            return [
                'job'        => $job,
                'stage'      => 'starting',
                'message'    => '升级进程正在启动…',
                'percent'    => 3,
                'finished'   => false,
                'success'    => null,
                'error'      => '',
                'updated_ts' => (int) @filemtime($activeFile),
            ];
        }

        $status = json_decode((string) @file_get_contents($file), true);
        if (!is_array($status)) {
            return null;
        }
        if (empty($status['finished']) && (int) ($status['updated_ts'] ?? 0) < time() - 1200) {
            $status['stale'] = true;
        }
        return $status;
    }

    protected function formatBytes(float $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
        return round($bytes / (1024 ** $power), $power >= 3 ? 1 : 0) . ' ' . $units[$power];
    }

    protected function writeJson(string $path, array $data): bool
    {
        $tmp = $path . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        return @rename($tmp, $path);
    }
}
