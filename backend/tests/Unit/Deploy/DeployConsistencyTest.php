<?php

namespace Tests\Unit\Deploy;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Coerência dos arquivos de implantação (deploy/): caminhos, rede de borda,
 * portas publicadas, upstream do Caddy e variáveis exigidas. Verificação
 * textual — a validação de execução é feita com docker compose / caddy validate.
 */
final class DeployConsistencyTest extends TestCase
{
    private static function file(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4).'/'.$path);
    }

    #[Test]
    public function scripts_use_the_single_srv_convention(): void
    {
        foreach (['deploy-n1rota.sh', 'backup-postgres.sh', 'restore-check.sh'] as $script) {
            $this->assertStringContainsString('BASE="${N1ROTA_BASE:-/srv/n1rota}"', self::file("deploy/scripts/{$script}"), $script);
        }
        $this->assertStringContainsString('BASE="${SITE_BASE:-/srv/nissitech-site}"', self::file('deploy/scripts/deploy-site.sh'));

        foreach (['deploy/', 'backend/.env.production.example'] as $root) {
            $paths = is_dir(dirname(__DIR__, 4).'/'.$root)
                ? glob(dirname(__DIR__, 4).'/'.$root.'{*,*/*,*/*/*}', GLOB_BRACE)
                : [dirname(__DIR__, 4).'/'.$root];
            foreach (array_filter($paths, 'is_file') as $path) {
                if (str_ends_with($path, 'README.md')) {
                    continue;
                }
                $this->assertStringNotContainsString('/opt/nissitech', (string) file_get_contents($path), basename($path).' usa /opt');
            }
        }

        foreach (['deploy-n1rota.sh', 'backup-postgres.sh', 'restore-check.sh', 'healthcheck.sh'] as $script) {
            $this->assertStringContainsString("/srv/n1rota/repo/deploy/scripts/{$script}", self::file('deploy/scripts/crontab.example').self::file('deploy/README.md'), $script);
        }
    }

    #[Test]
    public function remote_backups_only_leave_through_the_encrypted_path(): void
    {
        // Só backup-remote.sh fala com o rclone para enviar; ele exige remoto crypt.
        foreach (['backup-postgres.sh', 'restore-from-remote.sh', 'restore-check.sh', 'healthcheck.sh', 'deploy-n1rota.sh'] as $script) {
            $this->assertDoesNotMatchRegularExpression('/^\s*rclone\s+(copy|sync|move)/m', self::file("deploy/scripts/{$script}"), $script);
        }
        $remote = self::file('deploy/scripts/backup-remote.sh');
        $this->assertStringContainsString('exige-se \"crypt\"', $remote);
        $this->assertStringContainsString('scope = drive.file', $remote);
        $this->assertStringContainsString('rclone cryptcheck', $remote);
        // Retenção remota desligada por padrão (prazo ainda não aprovado).
        $this->assertStringContainsString('"${BACKUP_REMOTE_PRUNE:-false}" != "true"', $remote);
        $this->assertStringContainsString('remote_upload "$DIR/$FILE"', self::file('deploy/scripts/backup-postgres.sh'));
    }

    #[Test]
    public function access_logs_are_minimized(): void
    {
        $caddy = self::file('deploy/vps/Caddyfile');
        $this->assertStringContainsString('request>remote_ip ip_mask 24 48', $caddy);
        $this->assertStringContainsString('request>headers>User-Agent delete', $caddy);
        $this->assertStringContainsString('request>uri regexp \?.*$ ""', $caddy);

        $nginx = self::file('deploy/n1rota/nginx/n1rota.conf');
        $this->assertStringContainsString('access_log /dev/stdout n1rota_min;', $nginx);
        $format = (string) preg_replace('/^.*log_format n1rota_min[^\']*\'([^\']*)\'.*$/s', '$1', $nginx);
        foreach (['$remote_addr', '$http_user_agent', '$http_referer', '$request_uri', '$args', '$request'] as $variable) {
            $this->assertStringNotContainsString($variable.'"', $format, $variable);
        }
    }

    #[Test]
    public function laravel_services_reach_the_internet_while_postgres_stays_isolated(): void
    {
        $compose = self::file('deploy/n1rota/compose.yml');

        // app, worker e scheduler herdam a âncora x-laravel.
        $this->assertMatchesRegularExpression('/x-laravel:[\s\S]*?networks: \[internal, egress\]/', $compose);
        foreach (['app', 'worker', 'scheduler'] as $service) {
            $this->assertMatchesRegularExpression("/^  {$service}:\n    <<: \*laravel/m", $compose, $service);
        }
        // PostgreSQL só na rede sem saída; nginx na interna e na de borda.
        $this->assertMatchesRegularExpression('/^  postgres:[\s\S]*?^    networks: \[internal\]$/m', $compose);
        $this->assertMatchesRegularExpression('/^  web:[\s\S]*?^    networks: \[internal, edge\]$/m', $compose);
        $this->assertMatchesRegularExpression('/^  internal:\n    internal: true$/m', $compose);
        $this->assertMatchesRegularExpression('/^  egress: \{\}$/m', $compose);
    }

    #[Test]
    public function only_the_edge_proxy_publishes_ports(): void
    {
        $this->assertDoesNotMatchRegularExpression('/^\s+ports:/m', self::file('deploy/n1rota/compose.yml'));
        $this->assertMatchesRegularExpression('/"80:80"[\s\S]*"443:443"/', self::file('deploy/vps/compose.yml'));
    }

    #[Test]
    public function stack_and_edge_share_the_nissitech_edge_network(): void
    {
        $this->assertMatchesRegularExpression('/edge:\s+external: true\s+name: nissitech_edge/', self::file('deploy/n1rota/compose.yml'));
        $this->assertMatchesRegularExpression('/edge:\s+name: nissitech_edge\s+external: true/', self::file('deploy/vps/compose.yml'));
        $this->assertStringNotContainsString('nissitech_proxy', self::file('deploy/n1rota/compose.yml').self::file('deploy/vps/compose.yml'));
    }

    #[Test]
    public function caddy_reaches_the_stack_and_serves_the_current_site_release(): void
    {
        $caddyfile = self::file('deploy/vps/Caddyfile');
        $edge = self::file('deploy/vps/compose.yml');

        // Nome do contêiner = <N1ROTA_STACK padrão>-web-1, porta do nginx sem root.
        $this->assertStringContainsString('name: ${N1ROTA_STACK:-n1rota}', self::file('deploy/n1rota/compose.yml'));
        $this->assertStringContainsString('reverse_proxy n1rota-web-1:8080', $caddyfile);
        $this->assertStringContainsString('listen 8080;', self::file('deploy/n1rota/nginx/n1rota.conf'));
        // Diretório do site montado inteiro; o link current é resolvido a cada requisição.
        $this->assertStringContainsString('- /srv/nissitech-site:/srv/nissitech-site:ro', $edge);
        $this->assertStringContainsString('root * /srv/nissitech-site/current', $caddyfile);
        $this->assertStringContainsString('"$BASE/current"', self::file('deploy/scripts/deploy-site.sh'));
    }

    #[Test]
    public function required_variables_exist_in_the_examples(): void
    {
        preg_match_all('/\$\{([A-Z0-9_]+):\?/', self::file('deploy/n1rota/compose.yml'), $required);
        $example = self::file('deploy/n1rota/.env.compose.example');
        foreach ($required[1] as $variable) {
            $this->assertMatchesRegularExpression("/^{$variable}=/m", $example, $variable);
        }

        $production = self::file('backend/.env.production.example');
        foreach (['APP_KEY', 'DB_PASSWORD', 'DB_MIGRATION_PASSWORD', 'MAIL_HOST', 'MAIL_PASSWORD', 'N1ROTA_BILLING_GATEWAY', 'N1ROTA_SUPPORT_EMAIL'] as $variable) {
            $this->assertMatchesRegularExpression("/^{$variable}=/m", $production, $variable);
        }
        // Exemplos nunca trazem segredos preenchidos.
        foreach (['APP_KEY', 'DB_PASSWORD', 'DB_MIGRATION_PASSWORD', 'MAIL_PASSWORD'] as $secret) {
            $this->assertMatchesRegularExpression("/^{$secret}=$/m", $production, $secret);
        }
        $this->assertMatchesRegularExpression('/^N1ROTA_PG_SUPERUSER_PASSWORD=$/m', $example);
        $this->assertMatchesRegularExpression('/^N1ROTA_BILLING_GATEWAY=$/m', $production, 'produção nasce sem provedor de pagamento');
    }

    #[Test]
    public function referenced_deploy_files_exist(): void
    {
        $root = dirname(__DIR__, 4);
        foreach ([
            'deploy/n1rota/Dockerfile', 'deploy/n1rota/nginx/n1rota.conf', 'deploy/n1rota/php/production.ini',
            'deploy/n1rota/php/www.conf', 'deploy/n1rota/postgres/init/01-owner-role.sh', 'deploy/scripts/logrotate.example',
        ] as $path) {
            $this->assertFileExists("{$root}/{$path}");
        }
        foreach (['deploy-n1rota.sh', 'deploy-site.sh', 'backup-postgres.sh', 'restore-check.sh', 'healthcheck.sh'] as $script) {
            $this->assertStringStartsWith("#!/usr/bin/env bash\n", self::file("deploy/scripts/{$script}"));
            $this->assertStringContainsString('set -', self::file("deploy/scripts/{$script}"));
        }
    }
}
