<?php

namespace Tests\Feature\Server;

use App\Protocols\Shadowrocket;
use Tests\TestCase;

class ShadowrocketVlessUriTest extends TestCase
{
    private const UUID = '00000000-0000-0000-0000-000000000001';

    public function test_vless_encryption_tls_xhttp_uri_uses_shadowrocket_format(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'name' => 'xhttp node',
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => [
                    'server_name' => 'example.com',
                    'allow_insecure' => false,
                ],
                'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                'flow' => 'xtls-rprx-vision',
                'encryption' => [
                    'enabled' => true,
                    'encryption' => 'test-client-encryption',
                    'decryption' => 'test-server-decryption',
                ],
                'network' => 'xhttp',
                'network_settings' => [
                    'path' => '/test-path',
                    'host' => 'example.com',
                    'mode' => 'auto',
                ],
            ],
        ]));

        $this->assertSame('test-client-encryption:' . self::UUID . '@example.com:443', $this->decodeUserinfo($uri));
        $this->assertStringContainsString('tfo=1', $uri);
        $this->assertStringContainsString('udp=1', $uri);
        $this->assertStringContainsString('tls=1', $uri);
        $this->assertStringContainsString('peer=example.com', $uri);
        $this->assertStringContainsString('xtls=2', $uri);
        $this->assertStringContainsString('fingerprint=Chrome', $uri);
        $this->assertStringContainsString('obfs=xhttp', $uri);
        $this->assertStringContainsString('path=%2Ftest-path', $uri);
        $this->assertStringContainsString('obfsParam=example.com', $uri);
        $this->assertStringContainsString('mode=auto', $uri);
        $this->assertStringContainsString('remarks=xhttp%20node', $uri);
        $this->assertStringNotContainsString('test-server-decryption', $uri);
        $this->assertStringNotContainsString('security=', $uri);
        $this->assertStringNotContainsString('#', $uri);
    }

    public function test_vless_encryption_disabled_outputs_empty_prefix(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'encryption' => [
                    'enabled' => false,
                    'encryption' => 'test-client-encryption',
                    'decryption' => 'test-server-decryption',
                ],
                'network' => 'tcp',
            ],
        ]));

        $this->assertSame(':' . self::UUID . '@example.com:443', $this->decodeUserinfo($uri));
        $this->assertStringNotContainsString('test-client-encryption', $uri);
        $this->assertStringNotContainsString('test-server-decryption', $uri);
    }

    public function test_vless_encryption_enabled_without_client_value_falls_back_to_empty_prefix(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'encryption' => [
                    'enabled' => true,
                    'encryption' => null,
                    'decryption' => 'test-server-decryption',
                ],
                'network' => 'tcp',
            ],
        ]));

        $this->assertSame(':' . self::UUID . '@example.com:443', $this->decodeUserinfo($uri));
        $this->assertStringNotContainsString('test-server-decryption', $uri);
    }

    public function test_vless_reality_uri(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'host' => 'node.example.com',
            'port' => 8443,
            'protocol_settings' => [
                'tls' => 2,
                'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                'reality_settings' => [
                    'server_name' => 'example.com',
                    'public_key' => 'test-public-key',
                    'short_id' => 'test-short-id',
                ],
                'network' => 'tcp',
            ],
        ]));

        $this->assertSame(':' . self::UUID . '@node.example.com:8443', $this->decodeUserinfo($uri));
        $this->assertSame([
            'remarks' => 'test-node',
            'tfo' => '1',
            'udp' => '1',
            'tls' => '1',
            'peer' => 'example.com',
            'pbk' => 'test-public-key',
            'sid' => 'test-short-id',
            'fingerprint' => 'Chrome',
        ], $this->parseQuery($uri));
        $this->assertStringEndsWith("\r\n", $uri);
        $this->assertStringNotContainsString('#', $uri);
    }

    public function test_vless_ws_uri(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'ws',
                'network_settings' => [
                    'path' => '/ws-path',
                    'headers' => ['Host' => 'example.com'],
                ],
            ],
        ]));

        $this->assertStringContainsString('obfs=websocket', $uri);
        $this->assertStringContainsString('path=%2Fws-path', $uri);
        $this->assertStringContainsString('obfsParam=example.com', $uri);
    }

    public function test_vless_grpc_uri(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'grpc',
                'network_settings' => ['serviceName' => 'test-service'],
            ],
        ]));

        $this->assertStringContainsString('obfs=grpc', $uri);
        $this->assertStringContainsString('path=test-service', $uri);
        $this->assertStringContainsString('host=example.com', $uri);
    }

    public function test_vless_h2_and_httpupgrade_use_obfs_fields(): void
    {
        foreach (['h2', 'httpupgrade'] as $network) {
            $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
                'protocol_settings' => [
                    'network' => $network,
                    'network_settings' => [
                        'path' => '/upgrade',
                        'host' => 'transport.example.com',
                    ],
                ],
            ]));

            $query = $this->parseQuery($uri);
            $this->assertSame($network, $query['obfs']);
            $this->assertSame('/upgrade', $query['path']);
            $this->assertSame('transport.example.com', $query['obfsParam']);
        }
    }

    public function test_vless_ipv6_host_is_wrapped(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'host' => '2001:db8::1',
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'tcp',
            ],
        ]));

        $this->assertSame(':' . self::UUID . '@[2001:db8::1]:443', $this->decodeUserinfo($uri));
    }

    public function test_vless_name_is_encoded_in_remarks(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'name' => '中文 节点🇸🇬',
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'tcp',
            ],
        ]));

        $this->assertStringContainsString('remarks=' . rawurlencode('中文 节点🇸🇬'), $uri);
        $this->assertStringNotContainsString('中文 节点', $uri);
        $this->assertSame('中文 节点🇸🇬', $this->parseQuery($uri)['remarks']);
    }

    public function test_vless_tcp_http_header_is_mapped_to_shadowrocket_fields(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'tcp',
                'network_settings' => [
                    'header' => [
                        'type' => 'http',
                        'request' => [
                            'path' => ['/header-path'],
                            'headers' => ['Host' => ['example.com']],
                        ],
                    ],
                ],
            ],
        ]));

        $this->assertStringContainsString('obfs=http', $uri);
        $this->assertStringContainsString('path=%2Fheader-path', $uri);
        $this->assertStringContainsString('obfsParam=example.com', $uri);

        $query = $this->parseQuery($uri);
        $this->assertSame('http', $query['obfs']);
        $this->assertSame('/header-path', $query['path']);
        $this->assertSame('example.com', $query['obfsParam']);
    }

    public function test_vless_tcp_plain_header_emits_no_header_fields(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'tcp',
                'network_settings' => [
                    'header' => ['type' => 'none'],
                ],
            ],
        ]));

        $this->assertStringNotContainsString('type=', $uri);
        $this->assertStringNotContainsString('path=', $uri);
        $this->assertStringNotContainsString('obfs=', $uri);
    }

    public function test_vless_kcp_uses_shadowrocket_header_type_and_seed(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'network' => 'kcp',
                'network_settings' => [
                    'seed' => 'test-seed',
                    'header' => ['type' => 'srtp'],
                ],
            ],
        ]));

        $this->assertStringContainsString('obfs=kcp', $uri);
        $this->assertStringContainsString('type=srtp', $uri);
        $this->assertStringContainsString('path=test-seed', $uri);

        $query = $this->parseQuery($uri);
        $this->assertSame('kcp', $query['obfs']);
        $this->assertSame('srtp', $query['type']);
        $this->assertSame('test-seed', $query['path']);
    }

    public function test_vless_tfo_is_emitted(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['server_name' => 'example.com'],
                'network' => 'tcp',
            ],
        ]));

        $this->assertStringContainsString('tfo=1', $uri);
        $this->assertStringContainsString('udp=1', $uri);
        $this->assertStringContainsString('remarks=test-node', $uri);
    }

    public function test_vless_flow_does_not_enable_tls(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 0,
                'flow' => 'xtls-rprx-vision',
                'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                'network' => 'tcp',
            ],
        ]));

        $query = $this->parseQuery($uri);
        $this->assertSame('2', $query['xtls']);
        $this->assertArrayNotHasKey('tls', $query);
        $this->assertArrayNotHasKey('fingerprint', $query);
    }

    public function test_vless_tls_with_disabled_utls_omits_fingerprint(): void
    {
        $uri = Shadowrocket::buildVless(self::UUID, $this->makeServer([
            'protocol_settings' => [
                'tls' => 1,
                'tls_settings' => ['allow_insecure' => true],
                'utls' => ['enabled' => false, 'fingerprint' => 'chrome'],
                'network' => 'tcp',
            ],
        ]));

        $query = $this->parseQuery($uri);
        $this->assertSame('1', $query['tls']);
        $this->assertSame('1', $query['allowInsecure']);
        $this->assertArrayNotHasKey('fingerprint', $query);
    }

    private function decodeUserinfo(string $uri): string
    {
        $this->assertStringStartsWith('vless://', $uri);
        $userinfo = explode('?', substr($uri, strlen('vless://')), 2)[0];
        $decoded = base64_decode($userinfo, true);
        $this->assertIsString($decoded);
        return $decoded;
    }

    private function makeServer(array $overrides = []): array
    {
        return array_merge([
            'name' => 'test-node',
            'host' => 'example.com',
            'port' => 443,
            'protocol_settings' => [],
        ], $overrides);
    }

    private function parseQuery(string $uri): array
    {
        $query = parse_url(trim($uri), PHP_URL_QUERY);
        $result = [];
        foreach (explode('&', (string) $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $result[$key] = rawurldecode($value);
        }
        return $result;
    }
}
