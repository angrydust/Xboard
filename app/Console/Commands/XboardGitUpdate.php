<?php

namespace App\Console\Commands;

use App\Services\UpdateService;
use Illuminate\Console\Command;

class XboardGitUpdate extends Command
{
    protected $signature = 'xboard:git-update {--check : 仅检查更新，不执行拉取}';

    protected $description = '从 GitHub 拉取最新代码并平滑重启服务（热更新）';

    public function handle(UpdateService $updateService): int
    {
        $this->info('正在检查 GitHub 更新...');
        $info = $updateService->checkForUpdates(true);

        if (!empty($info['error'])) {
            $this->error($info['error']);
            return self::FAILURE;
        }

        $this->line(sprintf(
            '仓库: %s (%s) | 当前版本: %s | 最新版本: %s',
            $info['repo'] ?? '-',
            $info['branch'] ?? 'master',
            $info['current_version'] ?? 'unknown',
            $info['latest_version'] ?? 'unknown'
        ));

        if (!empty($info['is_local_newer'])) {
            $this->info('当前本地版本领先于远程仓库，无需更新。');
            return self::SUCCESS;
        }

        if (empty($info['has_update'])) {
            $this->info('当前已是最新版本。');
            return self::SUCCESS;
        }

        $this->info(sprintf('发现 %d 个新提交：', (int) ($info['ahead_by'] ?? count($info['update_logs'] ?? []))));
        foreach ($info['update_logs'] ?? [] as $log) {
            $this->line(sprintf('  - [%s] %s (%s)', $log['version'], $log['message'], $log['author']));
        }

        if (!empty($info['docker_files'])) {
            $this->warn('注意：本次更新包含容器环境/Dockerfile 变更：' . implode(', ', $info['docker_files']));
            $this->warn('建议在宿主机重新拉取镜像：docker compose pull && docker compose up -d');
        }

        if ($this->option('check')) {
            return self::SUCCESS;
        }

        $this->info('开始拉取最新代码并执行迁移与服务平滑重载...');
        $result = $updateService->executeUpdate(true);

        if (empty($result['success'])) {
            $this->error($result['message'] ?? '更新失败');
            return self::FAILURE;
        }

        $this->info($result['message']);
        return self::SUCCESS;
    }
}
