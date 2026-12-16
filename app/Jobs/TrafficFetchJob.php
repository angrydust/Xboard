<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 1;
    public $timeout = 120;

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        $processedUserIds = [];
        $rate = (float) ($this->server['rate'] ?? 1);

        try {
            foreach ($this->data as $uid => $v) {
                if (!is_array($v) || !isset($v[0], $v[1]) || !is_numeric($v[0]) || !is_numeric($v[1])) {
                    continue;
                }
                $u = max(0, (int) round((float) $v[0] * $rate));
                $d = max(0, (int) round((float) $v[1] * $rate));
                User::where('id', $uid)
                    ->incrementEach(
                        [
                            'u' => $u,
                            'd' => $d,
                        ],
                        ['t' => time()]
                    );
                $processedUserIds[] = (int) $uid;
            }
        } finally {
            if (!empty($processedUserIds)) {
                Redis::sadd('traffic:pending_check', ...$processedUserIds);
            }
        }
    }
}
