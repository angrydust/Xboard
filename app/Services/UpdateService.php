<?php

namespace App\Services;

use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class UpdateService
{
    const UPDATE_CHECK_CACHE_TTL = 60; // seconds for non-forced checks
    const DEFAULT_REPO = 'angrydust/Xboard';
    const DEFAULT_BRANCH = 'master';
    const CACHE_UPDATE_INFO = 'UPDATE_INFO';
    const CACHE_LAST_CHECK = 'LAST_UPDATE_CHECK';
    const CACHE_UPDATE_LOCK = 'UPDATE_LOCK';
    const CACHE_VERSION = 'CURRENT_VERSION';
    const CACHE_VERSION_DATE = 'CURRENT_VERSION_DATE';

    /**
     * Get current version from cache or generate new one
     */
    public function getCurrentVersion(): string
    {
        $date = Cache::get(self::CACHE_VERSION_DATE) ?? date('Ymd');
        $hash = Cache::rememberForever(self::CACHE_VERSION, function () {
            return $this->getCurrentCommit();
        });
        return $date . '-' . $hash;
    }

    /**
     * Update version cache
     */
    public function updateVersionCache(): void
    {
        try {
            $result = $this->runGit('log -1 --format=%cd:%H --date=format:%Y%m%d');
            if ($result->successful() && str_contains(trim($result->output()), ':')) {
                [$date, $hash] = explode(':', trim($result->output()), 2);
                Cache::forever(self::CACHE_VERSION_DATE, $date);
                Cache::forever(self::CACHE_VERSION, substr($hash, 0, 7));
                return;
            }
        } catch (\Throwable $e) {
            Log::error('Failed to get version with date: ' . $e->getMessage());
        }

        Cache::forever(self::CACHE_VERSION_DATE, date('Ymd'));
        $fallbackHash = $this->getCurrentCommit();
        Cache::forever(self::CACHE_VERSION, $fallbackHash);
    }

    /**
     * Check GitHub for updates and classify whether web hot-update is supported
     */
    public function checkForUpdates(bool $force = false): array
    {
        if (!$force) {
            $cached = Cache::get(self::CACHE_UPDATE_INFO);
            if (is_array($cached) && ($cached['current_version'] ?? null) === $this->getCurrentCommit()) {
                return $cached;
            }
        }

        $repo = $this->getRepositorySlug();
        $branch = $this->getCurrentBranch();
        $currentFull = $this->getCurrentFullCommit();
        $currentShort = $currentFull ? $this->formatCommitHash($currentFull) : 'unknown';

        $baseInfo = [
            'has_update' => false,
            'is_local_newer' => false,
            'can_web_update' => false,
            'update_mode' => 'up_to_date', // up_to_date | web | cli_docker | cli_git
            'block_reason' => null,
            'cli_command' => null,
            'repo' => $repo,
            'branch' => $branch,
            'current_version' => $currentShort,
            'latest_version' => $currentShort,
            'ahead_by' => 0,
            'requires_composer' => false,
            'requires_migration' => false,
            'requires_submodule' => false,
            'docker_files' => [],
            'update_logs' => [],
            'download_url' => "https://github.com/{$repo}/tree/{$branch}",
            'published_at' => '',
            'author' => '',
            'checked_at' => now()->toIso8601String(),
            'error' => null,
        ];

        try {
            $headResponse = $this->githubHttp()->get(
                "https://api.github.com/repos/{$repo}/commits/{$branch}"
            );

            if (!$headResponse->successful()) {
                $baseInfo['error'] = 'GitHub API 请求失败 (HTTP ' . $headResponse->status() . ')';
                return $baseInfo;
            }

            $headData = $headResponse->json();
            $latestFull = $headData['sha'] ?? '';
            if (!is_string($latestFull) || $latestFull === '') {
                $baseInfo['error'] = '无法解析 GitHub 最新提交信息';
                return $baseInfo;
            }

            $latestShort = $this->formatCommitHash($latestFull);
            $baseInfo['latest_version'] = $latestShort;
            $baseInfo['download_url'] = $headData['html_url'] ?? $baseInfo['download_url'];
            $baseInfo['published_at'] = $headData['commit']['author']['date'] ?? '';
            $baseInfo['author'] = $headData['commit']['author']['name'] ?? '';

            if ($currentFull !== '' && str_starts_with($latestFull, $currentFull)) {
                $this->setLastCheckTime();
                Cache::put(self::CACHE_UPDATE_INFO, $baseInfo, now()->addSeconds(self::UPDATE_CHECK_CACHE_TTL));
                return $baseInfo;
            }

            // Use GitHub Compare API (works accurately even on shallow --depth 1 clones)
            $commits = [];
            $changedFiles = [];
            $isLocalNewer = false;
            $hasUpdate = true;
            $aheadBy = 1;

            if ($currentFull !== '') {
                $compareResponse = $this->githubHttp()->get(
                    "https://api.github.com/repos/{$repo}/compare/{$currentFull}...{$latestFull}"
                );

                if ($compareResponse->successful()) {
                    $compare = $compareResponse->json();
                    $status = $compare['status'] ?? '';

                    if ($status === 'identical') {
                        $hasUpdate = false;
                        $aheadBy = 0;
                    } elseif ($status === 'behind') {
                        $hasUpdate = false;
                        $isLocalNewer = true;
                        $aheadBy = 0;
                    } else {
                        // 'ahead' (remote ahead of local) or 'diverged'
                        $hasUpdate = (int) ($compare['ahead_by'] ?? 0) > 0;
                        $aheadBy = (int) ($compare['ahead_by'] ?? 0);
                        foreach (array_reverse($compare['commits'] ?? []) as $c) {
                            $commits[] = [
                                'version' => $this->formatCommitHash((string) ($c['sha'] ?? '')),
                                'message' => strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: '',
                                'author' => (string) ($c['commit']['author']['name'] ?? ''),
                                'date' => (string) ($c['commit']['author']['date'] ?? ''),
                                'url' => (string) ($c['html_url'] ?? ''),
                            ];
                        }
                        foreach ($compare['files'] ?? [] as $f) {
                            if (!empty($f['filename'])) {
                                $changedFiles[] = (string) $f['filename'];
                            }
                        }
                    }
                } else {
                    // Fallback when current commit is not on GitHub (e.g., local-only commit)
                    $commits[] = [
                        'version' => $latestShort,
                        'message' => strtok((string) ($headData['commit']['message'] ?? ''), "\n") ?: '',
                        'author' => $baseInfo['author'],
                        'date' => $baseInfo['published_at'],
                        'url' => $baseInfo['download_url'],
                    ];
                }
            } else {
                $commits[] = [
                    'version' => $latestShort,
                    'message' => strtok((string) ($headData['commit']['message'] ?? ''), "\n") ?: '',
                    'author' => $baseInfo['author'],
                    'date' => $baseInfo['published_at'],
                    'url' => $baseInfo['download_url'],
                ];
            }

            $baseInfo['has_update'] = $hasUpdate;
            $baseInfo['is_local_newer'] = $isLocalNewer;
            $baseInfo['ahead_by'] = $aheadBy;
            $baseInfo['update_logs'] = array_slice($commits, 0, 20);

            if ($hasUpdate) {
                $classification = $this->classifyUpdateCapability($changedFiles);
                $baseInfo = array_merge($baseInfo, $classification);
            }

            $this->setLastCheckTime();
            Cache::put(self::CACHE_UPDATE_INFO, $baseInfo, now()->addSeconds(self::UPDATE_CHECK_CACHE_TTL));
            return $baseInfo;
        } catch (\Throwable $e) {
            Log::error('Update check failed: ' . $e->getMessage());
            $baseInfo['error'] = '检查更新失败: ' . $e->getMessage();
            return $baseInfo;
        }
    }

    /**
     * Execute git hot-update, migrations, cache clear, and graceful service reload
     */
    public function executeUpdate(bool $fromCli = false): array
    {
        $updateInfo = $this->checkForUpdates(true);

        if (!empty($updateInfo['error'])) {
            return [
                'success' => false,
                'message' => $updateInfo['error'],
            ];
        }

        if ($updateInfo['is_local_newer']) {
            return [
                'success' => false,
                'message' => '当前本地版本领先于远程仓库，无需更新',
            ];
        }

        if (!$updateInfo['has_update']) {
            return [
                'success' => false,
                'message' => '当前已经是最新版本',
            ];
        }

        if (!$fromCli && !$updateInfo['can_web_update']) {
            return [
                'success' => false,
                'message' => $updateInfo['block_reason'] ?: '当前更新无法在 Web 端执行，请使用命令行更新',
                'update_mode' => $updateInfo['update_mode'],
                'cli_command' => $updateInfo['cli_command'],
                'docker_files' => $updateInfo['docker_files'],
            ];
        }

        $lock = Cache::lock(self::CACHE_UPDATE_LOCK, 300);
        if (!$lock->get()) {
            return [
                'success' => false,
                'message' => '已有更新任务正在执行中，请稍候',
            ];
        }

        try {
            $oldVersion = $updateInfo['current_version'];
            $branch = $updateInfo['branch'] ?: self::DEFAULT_BRANCH;

            $composerLockPath = base_path('composer.lock');
            $gitmodulesPath = base_path('.gitmodules');
            $oldComposerHash = file_exists($composerLockPath) ? md5_file($composerLockPath) : '';
            $oldGitmodulesHash = file_exists($gitmodulesPath) ? md5_file($gitmodulesPath) : '';

            // 1. Fetch & reset code from origin
            $this->pullLatestCode($branch);

            // 2. Update submodules only if needed
            $newGitmodulesHash = file_exists($gitmodulesPath) ? md5_file($gitmodulesPath) : '';
            $adminManifestExists = file_exists(public_path('assets/admin/manifest.json'));
            if ($newGitmodulesHash !== $oldGitmodulesHash || ($updateInfo['requires_submodule'] ?? false) || !$adminManifestExists) {
                $subResult = $this->runGit('submodule update --init --recursive --force', 180);
                if (!$subResult->successful()) {
                    Log::warning('Git submodule update warning: ' . $subResult->errorOutput());
                }
            }

            // 3. Run composer install only when composer.lock changed
            $newComposerHash = file_exists($composerLockPath) ? md5_file($composerLockPath) : '';
            $composerRan = false;
            if ($newComposerHash !== $oldComposerHash && $newComposerHash !== '') {
                $composerResult = Process::path(base_path())
                    ->timeout(300)
                    ->run('composer install --no-dev --optimize-autoloader --no-interaction --no-security-blocking');
                if (!$composerResult->successful()) {
                    throw new \RuntimeException('Composer 依赖安装失败: ' . trim($composerResult->errorOutput() ?: $composerResult->output()));
                }
                $composerRan = true;
            }

            // 4. Run database migrations & refresh plugins/theme
            $this->runMigrations();
            try {
                PluginManager::installDefaultPlugins();
            } catch (\Throwable $e) {
                Log::warning('installDefaultPlugins skipped: ' . $e->getMessage());
            }
            try {
                app(ThemeService::class)->refreshCurrentTheme();
            } catch (\Throwable $e) {
                Log::warning('refreshCurrentTheme skipped: ' . $e->getMessage());
            }

            // 5. Clear framework caches & refresh version cache
            $this->clearCache();
            $this->updateVersionCache();
            Cache::forget(self::CACHE_UPDATE_INFO);

            $newVersion = $this->getCurrentCommit();

            // 6. Gracefully reload Octane / Horizon / WS-Server
            $this->scheduleServiceReload($fromCli);

            $lock->release();

            return [
                'success' => true,
                'message' => "更新成功（{$oldVersion} → {$newVersion}），服务正在平滑重启",
                'version' => $newVersion,
                'from_version' => $oldVersion,
                'to_version' => $newVersion,
                'composer_updated' => $composerRan,
                'reloading' => true,
            ];
        } catch (\Throwable $e) {
            Log::error('Update execution failed: ' . $e->getMessage());
            $lock->release();

            return [
                'success' => false,
                'message' => '更新失败: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Classify whether the pending update can be applied via Web hot-update
     */
    protected function classifyUpdateCapability(array $changedFiles): array
    {
        $dockerFiles = [];
        $requiresComposer = false;
        $requiresMigration = false;
        $requiresSubmodule = false;

        foreach ($changedFiles as $file) {
            if (
                $file === 'Dockerfile'
                || str_starts_with($file, '.docker/')
                || preg_match('/^docker-compose.*\.ya?ml$/i', $file)
            ) {
                $dockerFiles[] = $file;
            }
            if ($file === 'composer.json' || $file === 'composer.lock') {
                $requiresComposer = true;
            }
            if (str_starts_with($file, 'database/migrations/')) {
                $requiresMigration = true;
            }
            if ($file === '.gitmodules' || str_starts_with($file, 'public/assets/admin')) {
                $requiresSubmodule = true;
            }
        }

        if (!empty($dockerFiles)) {
            return [
                'can_web_update' => false,
                'update_mode' => 'cli_docker',
                'block_reason' => '本次更新包含容器运行环境或 Dockerfile 变更，无法通过 Web 热更新，请在宿主机命令行更新 Docker 镜像。',
                'cli_command' => 'docker compose pull && docker compose up -d',
                'requires_composer' => $requiresComposer,
                'requires_migration' => $requiresMigration,
                'requires_submodule' => $requiresSubmodule,
                'docker_files' => $dockerFiles,
            ];
        }

        if (!is_dir(base_path('.git'))) {
            return [
                'can_web_update' => false,
                'update_mode' => 'cli_docker',
                'block_reason' => '当前运行目录不是 Git 仓库，无法在 Web 端拉取代码，请在宿主机命令行更新容器镜像。',
                'cli_command' => 'docker compose pull && docker compose up -d',
                'requires_composer' => $requiresComposer,
                'requires_migration' => $requiresMigration,
                'requires_submodule' => $requiresSubmodule,
                'docker_files' => [],
            ];
        }

        if (!is_writable(base_path()) || !is_writable(base_path('.git'))) {
            return [
                'can_web_update' => false,
                'update_mode' => 'cli_git',
                'block_reason' => '当前 Web 进程对代码目录无写入权限，请在命令行执行一键更新。',
                'cli_command' => 'docker compose exec web php artisan xboard:git-update',
                'requires_composer' => $requiresComposer,
                'requires_migration' => $requiresMigration,
                'requires_submodule' => $requiresSubmodule,
                'docker_files' => [],
            ];
        }

        return [
            'can_web_update' => true,
            'update_mode' => 'web',
            'block_reason' => null,
            'cli_command' => null,
            'requires_composer' => $requiresComposer,
            'requires_migration' => $requiresMigration,
            'requires_submodule' => $requiresSubmodule,
            'docker_files' => [],
        ];
    }

    protected function pullLatestCode(string $branch): void
    {
        $branchArg = escapeshellarg($branch);

        $fetchResult = $this->runGit("fetch --depth 1 origin {$branchArg}", 120);
        if (!$fetchResult->successful()) {
            throw new \RuntimeException('拉取远程代码失败: ' . trim($fetchResult->errorOutput() ?: $fetchResult->output()));
        }

        $resetResult = $this->runGit('reset --hard FETCH_HEAD', 60);
        if (!$resetResult->successful()) {
            throw new \RuntimeException('切换最新代码失败: ' . trim($resetResult->errorOutput() ?: $resetResult->output()));
        }
    }

    protected function runMigrations(): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true]);
        if ($exitCode !== 0) {
            throw new \RuntimeException('数据库迁移失败: ' . trim(Artisan::output()));
        }
    }

    protected function clearCache(): void
    {
        foreach (['config:clear', 'view:clear', 'route:clear'] as $command) {
            try {
                Artisan::call($command);
            } catch (\Throwable $e) {
                Log::warning("Cache clear ({$command}) warning: " . $e->getMessage());
            }
        }
    }

    /**
     * Gracefully reload Octane, Horizon, and WS server.
     * In Web requests, delay 1s in a detached shell so the HTTP JSON response finishes cleanly first.
     */
    protected function scheduleServiceReload(bool $sync = false): void
    {
        $php = escapeshellarg(PHP_BINARY ?: 'php');
        $artisan = escapeshellarg(base_path('artisan'));
        $wsPidFile = escapeshellarg(storage_path('logs/xboard-ws-server.pid'));

        $reloadCmd = implode('; ', [
            "{$php} {$artisan} horizon:terminate >/dev/null 2>&1 || true",
            "if [ -f {$wsPidFile} ]; then kill -TERM \"\$(cat {$wsPidFile})\" >/dev/null 2>&1 || true; fi",
            "{$php} {$artisan} octane:reload >/dev/null 2>&1 || true",
        ]);

        if ($sync) {
            Process::path(base_path())->timeout(30)->run($reloadCmd);
            return;
        }

        $detached = sprintf('nohup sh -c %s >/dev/null 2>&1 &', escapeshellarg("sleep 1; {$reloadCmd}"));
        Process::path(base_path())->timeout(10)->run($detached);
    }

    protected function getRepositorySlug(): string
    {
        $configured = config('app.update_repo');
        if (is_string($configured) && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $configured)) {
            return $configured;
        }

        try {
            $result = $this->runGit('remote get-url origin', 10);
            if ($result->successful()) {
                $url = trim($result->output());
                if (preg_match('#github\.com[:/]([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(?:\.git)?$#', $url, $m)) {
                    return $m[1];
                }
            }
        } catch (\Throwable) {
        }

        return self::DEFAULT_REPO;
    }

    protected function getCurrentBranch(): string
    {
        try {
            $result = $this->runGit('rev-parse --abbrev-ref HEAD', 10);
            if ($result->successful()) {
                $branch = trim($result->output());
                if ($branch !== '' && $branch !== 'HEAD') {
                    return $branch;
                }
            }
        } catch (\Throwable) {
        }

        return self::DEFAULT_BRANCH;
    }

    protected function getCurrentFullCommit(): string
    {
        try {
            $result = $this->runGit('rev-parse HEAD', 10);
            if ($result->successful()) {
                $hash = trim($result->output());
                if (preg_match('/^[0-9a-f]{7,40}$/i', $hash)) {
                    return $hash;
                }
            }
        } catch (\Throwable $e) {
            Log::error('Failed to get current commit: ' . $e->getMessage());
        }

        return '';
    }

    protected function getCurrentCommit(): string
    {
        $full = $this->getCurrentFullCommit();
        return $full !== '' ? $this->formatCommitHash($full) : 'unknown';
    }

    protected function formatCommitHash(string $hash): string
    {
        return substr($hash, 0, 7);
    }

    protected function runGit(string $args, int $timeout = 30)
    {
        $cmd = sprintf('git -c safe.directory=%s %s', escapeshellarg(base_path()), $args);
        return Process::path(base_path())->timeout($timeout)->run($cmd);
    }

    protected function githubHttp()
    {
        return Http::timeout(15)->withHeaders([
            'Accept' => 'application/vnd.github.v3+json',
            'User-Agent' => 'XBoard-Update-Checker',
        ]);
    }

    public function getLastCheckTime()
    {
        return Cache::get(self::CACHE_LAST_CHECK, null);
    }

    protected function setLastCheckTime(): void
    {
        Cache::put(self::CACHE_LAST_CHECK, now()->timestamp, now()->addDays(30));
    }

    public function getCachedUpdateInfo(): array
    {
        return Cache::get(self::CACHE_UPDATE_INFO, [
            'has_update' => false,
            'is_local_newer' => false,
            'can_web_update' => false,
            'update_mode' => 'up_to_date',
            'block_reason' => null,
            'cli_command' => null,
            'latest_version' => $this->getCurrentCommit(),
            'current_version' => $this->getCurrentCommit(),
            'update_logs' => [],
            'download_url' => '',
            'published_at' => '',
            'author' => '',
        ]);
    }
}
