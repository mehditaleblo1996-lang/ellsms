<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/DeployNotice.php';

/**
 * deploy.sh — a deploy does only what the files changed since the last one need. Runs the real
 * script in a throwaway git checkout with a `docker` stand-in on PATH that records its arguments.
 */
final class DeployScriptTest extends TestCase
{
    private string $dir;
    private string $work;
    private string $server;
    private string $log;

    protected function setUp(): void
    {
        if (trim((string)shell_exec('command -v git')) === '' || trim((string)shell_exec('command -v bash')) === '') {
            $this->markTestSkipped('needs git and bash');
        }
        $this->dir = sys_get_temp_dir() . '/ellsms_deploy_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/bin', 0777, true);
        $this->log = $this->dir . '/docker.log';
        $this->work = $this->dir . '/work';
        $this->server = $this->dir . '/server';

        // docker: log the call; answer `compose ps --status running --services` and the final state
        // check from files; keep what is piped into the Telegram notice; fail what `fail` names.
        file_put_contents($this->dir . '/bin/docker', "#!/usr/bin/env bash\n"
            . "echo \"\$*\" >> '{$this->log}'\n"
            . "if [ \"\$*\" = 'compose ps --status running --services' ]; then cat '{$this->dir}/running' 2>/dev/null; fi\n"
            . "case \"\$*\" in 'compose ps --all --format'*) cat '{$this->dir}/states' 2>/dev/null; exit 0 ;; esac\n"
            . "case \"\$*\" in *deploy-notify.php) n=\$(ls '{$this->dir}' | grep -c '^notice'); cat > '{$this->dir}/notice'\$n; echo 4711; exit \$(cat '{$this->dir}/notify_exit' 2>/dev/null || echo 0) ;; esac\n"
            . "cat >/dev/null 2>&1 < /dev/stdin || true\n"
            . "[ -f '{$this->dir}/fail' ] && [ \"\$*\" = \"\$(cat '{$this->dir}/fail')\" ] && exit 17\nexit 0\n");
        chmod($this->dir . '/bin/docker', 0755);
        $this->running(['app', 'worker', 'api-dispatch-worker', 'status-worker', 'scheduler', 'mysql', 'mongo', 'smpp-bridge', 'tg-worker', 'mock-sms-gateway']);

        $this->sh("git init -q --bare '{$this->dir}/origin.git'");
        $this->sh("git clone -q '{$this->dir}/origin.git' '{$this->work}' 2>/dev/null");
        foreach (['db/migrations', 'app', 'cron', 'docs', 'docker', 'public', 'smpp-bridge'] as $d) mkdir($this->work . '/' . $d, 0777, true);
        copy(dirname(__DIR__, 2) . '/deploy.sh', $this->work . '/deploy.sh');
        chmod($this->work . '/deploy.sh', 0755);
        file_put_contents($this->work . '/db/ellsms_extra.sql', "SELECT 1;\n");
        file_put_contents($this->work . '/.gitignore', ".env\n");
        $this->commit($this->work, 'first');
        $this->sh("git clone -q '{$this->dir}/origin.git' '{$this->server}'");
        file_put_contents($this->server . '/.env', "AUDIT_MONGO_PASSWORD=x\nBACKEND_DB_HOST=db\nBACKEND_DB_USER=u\nBACKEND_DB_PASS=p\nBACKEND_DB_NAME=n\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) $this->sh("rm -rf '{$this->dir}'");
    }

    private function sh(string $command): string
    {
        exec($command . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, $command . "\n" . implode("\n", $out));
        return implode("\n", $out);
    }

    private function commit(string $repo, string $message): void
    {
        $this->sh("cd '{$repo}' && git add -A && git -c user.name=t -c user.email=t@example.org commit -q -m '{$message}' && git push -q origin HEAD 2>/dev/null");
    }

    /** A change pushed from the developer's checkout. */
    private function push(array $files): void
    {
        foreach ($files as $file) {
            @mkdir(dirname($this->work . '/' . $file), 0777, true);
            file_put_contents($this->work . '/' . $file, bin2hex(random_bytes(8)) . "\n", FILE_APPEND);
        }
        $this->commit($this->work, 'change');
    }

    private function running(array $services): void
    {
        file_put_contents($this->dir . '/running', $services === [] ? '' : implode("\n", $services) . "\n");
    }

    /**
     * Runs deploy.sh on the "server"; returns [its output, the docker calls it made]. The calls behind
     * the Telegram notice are left out; what they sent is in notices().
     */
    private function deploy(string $args = '', int $expectedExit = 0): array
    {
        @unlink($this->log);
        array_map('unlink', glob($this->dir . '/notice[0-9]*') ?: []);
        exec("cd '{$this->server}' && DEPLOY_SETTLE_SECONDS=0 PATH='{$this->dir}/bin':\$PATH bash ./deploy.sh {$args} 2>&1", $lines, $code);
        $out = implode("\n", $lines);
        $this->assertSame($expectedExit, $code, $out);
        $calls = $this->withoutNoticeCalls( is_file($this->log) ? array_values(array_filter(explode("\n", (string)file_get_contents($this->log)))) : []);
        return [$out, $calls];
    }

    private function withoutNoticeCalls(array $calls): array
    {
        $kept = [];
        foreach ($calls as $call) {
            if (str_contains($call, 'deploy-notify.php')) {
                array_pop($kept); // the «is the app running?» check just before it
            } elseif (!str_starts_with($call, 'compose ps --all --format') && !str_starts_with($call, 'image inspect')) {
                $kept[] = $call;
            }
        }
        return $kept;
    }

    /** @return list<array<string, mixed>> what the last deploy told cron/deploy-notify.php, in order */
    private function notices(): array
    {
        $files = glob($this->dir . '/notice[0-9]*') ?: [];
        natsort($files);
        return array_map(static fn(string $f): array => \deploy_notice_parse((string)file_get_contents($f)), array_values($files));
    }

    private function firstDeploy(): void
    {
        [$out, $calls] = $this->deploy();
        $this->assertStringContainsString('Full deploy: there is no record of a previous deploy', $out);
        $this->assertContains('compose build', $calls);
        $this->assertContains('compose run --rm --no-deps -T app php cron/db-migrate.php --apply', $calls);
        $this->assertContains('compose up -d', $calls);
        $this->assertNotContains('compose restart worker status-worker scheduler', $calls);
    }

    public function testTheFirstDeployIsAFullOneAndRecordsItsCommit(): void
    {
        $this->firstDeploy();
        $this->assertSame(trim($this->sh("cd '{$this->server}' && git rev-parse HEAD")), trim((string)file_get_contents($this->server . '/.git/ellsms-deployed-rev')));
    }

    public function testDocumentationAndPublicFilesNeedNothingButThePull(): void
    {
        $this->firstDeploy();
        $this->push(['docs/guide.md', 'public/guide.php', 'README.md', 'integrations/Guide.pdf', 'tests/Unit/XTest.php', 'sdk/js/index.js']);
        [$out, $calls] = $this->deploy();
        $this->assertStringContainsString('6 file(s) changed', $out);
        $this->assertStringContainsString('nothing but the new files', $out);
        $this->assertSame(['compose ps --status running --services', 'compose up -d', 'compose ps'], $calls);
        $this->assertFileExists($this->server . '/docs/guide.md', 'the pull brought the files');
    }

    public function testAppCodeRestartsTheWorkersButNeverTheWebContainerOrADatabase(): void
    {
        $this->firstDeploy();
        $this->push(['app/Thing.php', 'docs/thing.md']);
        [, $calls] = $this->deploy();
        $this->assertContains('compose restart worker status-worker scheduler', $calls);
        $this->assertSame([], preg_grep('/build|db-migrate|ellsms_extra|compose run/', $calls), implode("\n", $calls));
    }

    public function testDispatchChildLoadsNewCodeWithoutRestartingItsSupervisor(): void
    {
        $this->firstDeploy();
        $this->push(['cron/api-dispatch.php', 'app/ApiDispatch.php']);
        [, $calls] = $this->deploy();
        $this->assertSame(['compose restart worker status-worker scheduler'], array_values(preg_grep('/^compose restart /', $calls)));
    }

    public function testDispatchSupervisorChangeRestartsItAfterMigrations(): void
    {
        $this->firstDeploy();
        $this->push(['cron/api-dispatch-supervisor.php', 'db/migrations/2027_01_05_x.sql']);
        [$out, $calls] = $this->deploy();
        $this->assertStringContainsString('Needed: migrations workers dispatch_supervisor', $out);
        $migrate = array_search('compose exec -T app php cron/db-migrate.php --apply', $calls, true);
        $restart = array_search('compose restart worker api-dispatch-worker status-worker scheduler', $calls, true);
        $this->assertNotFalse($migrate);
        $this->assertNotFalse($restart);
        $this->assertLessThan($restart, $migrate);
    }

    public function testComposeChangesUseUpWithoutAnExplicitDispatchRestart(): void
    {
        $this->firstDeploy();
        $this->push(['docker-compose.yml']);
        [, $calls] = $this->deploy();
        $this->assertContains('compose up -d', $calls);
        $this->assertSame([], preg_grep('/^compose restart /', $calls));
    }

    public function testAMigrationIsAppliedInTheRunningAppContainerBeforeTheWorkersRestart(): void
    {
        $this->firstDeploy();
        $this->push(['db/migrations/2026_01_01_x.sql', 'app/Thing.php']);
        [, $calls] = $this->deploy();
        $migrate = array_search('compose exec -T app php cron/db-migrate.php --apply', $calls, true);
        $restart = array_search('compose restart worker status-worker scheduler', $calls, true);
        $this->assertNotFalse($migrate, implode("\n", $calls));
        $this->assertNotFalse($restart);
        $this->assertLessThan($restart, $migrate);
        $reopen = array_search('compose exec -T app php cron/gateway-status-reopen.php --gateway=pishgamrayan --apply --once', $calls, true);
        $this->assertNotFalse($reopen, 'the one-off data step runs with the migrations');
        $this->assertGreaterThan($migrate, $reopen);
        $this->assertSame([], preg_grep('/build|mysql/', $calls), 'the base schema file did not change');
    }

    public function testTheBaseSchemaFileIsAppliedOnlyWhenItChanged(): void
    {
        $this->firstDeploy();
        $this->push(['db/ellsms_extra.sql']);
        [, $calls] = $this->deploy();
        $this->assertCount(1, preg_grep('/^compose exec -T app mysql /', $calls), implode("\n", $calls));
        $this->assertSame([], preg_grep('/db-migrate|restart|build/', $calls));
    }

    public function testADockerfileChangeRebuildsOnlyThePhpImage(): void
    {
        $this->firstDeploy();
        $this->push(['docker/Dockerfile', 'app/Thing.php', 'db/migrations/2026_01_02_y.sql']);
        [, $calls] = $this->deploy();
        $this->assertContains('compose build app', $calls);
        // The image changed: the migration runs in a container of the NEW image, and `up -d`
        // recreates the PHP containers, so there is no separate restart.
        $this->assertContains('compose run --rm --no-deps -T app php cron/db-migrate.php --apply', $calls);
        $this->assertSame([], preg_grep('/restart|exec/', $calls), implode("\n", $calls));

        $this->push(['smpp-bridge/src/Main.java', 'docker/grafana/dashboards/x.json']);
        [, $calls] = $this->deploy();
        $this->assertContains('compose build smpp-bridge', $calls);
        $this->assertSame([], preg_grep('/restart|build app|db-migrate/', $calls), implode("\n", $calls));
    }

    public function testAChangePulledByHandIsStillDeployed(): void
    {
        $this->firstDeploy();
        $this->push(['app/Thing.php']);
        $this->sh("cd '{$this->server}' && git pull -q --ff-only");
        [$out, $calls] = $this->deploy();
        $this->assertStringContainsString('1 file(s) changed', $out);
        $this->assertContains('compose restart worker status-worker scheduler', $calls);
    }

    public function testAStackThatIsDownOrAForcedDeployIsAFullOne(): void
    {
        $this->firstDeploy();
        $this->push(['docs/x.md']);
        $this->running([]);
        [$out, $calls] = $this->deploy();
        $this->assertStringContainsString('Full deploy: the app container is not running', $out);
        $this->assertContains('compose build', $calls);

        $this->running(['app', 'worker']);
        [$out, $calls] = $this->deploy('--full');
        $this->assertStringContainsString('Full deploy: --full was given', $out);
        $this->assertContains('compose build', $calls);
        $this->assertContains('compose up -d', $calls);
    }

    public function testPlanPullsNothingAndChangesNothing(): void
    {
        $this->firstDeploy();
        $this->push(['app/Thing.php']);
        $before = trim($this->sh("cd '{$this->server}' && git rev-parse HEAD"));
        [$out, $calls] = $this->deploy('--plan');
        $this->assertStringContainsString('0 file(s) changed', $out, 'the change is not pulled yet');
        $this->assertSame($before, trim($this->sh("cd '{$this->server}' && git rev-parse HEAD")));
        $this->assertSame(['compose ps --status running --services'], $calls);

        $this->sh("cd '{$this->server}' && git pull -q --ff-only");
        [$out, $calls] = $this->deploy('--plan');
        $this->assertStringContainsString('Needed: workers', $out);
        $this->assertSame(['compose ps --status running --services'], $calls);
        $this->assertSame($before, trim((string)file_get_contents($this->server . '/.git/ellsms-deployed-rev')), 'a plan records nothing');
    }

    public function testANewDeployScriptTakesOverInTheSameRun(): void
    {
        $this->firstDeploy();
        file_put_contents($this->work . '/deploy.sh', "\n# a later version\n", FILE_APPEND);
        $this->commit($this->work, 'newer deploy.sh');
        [$out] = $this->deploy();
        $this->assertStringContainsString('deploy.sh itself changed; continuing with the new one.', $out);
        $this->assertSame(1, substr_count($out, 'continuing with the new one'), 'exactly one hand-over');
        $this->assertStringContainsString('==> Done.', $out);
    }

    public function testTelegramIsToldAboutTheStartAndTheResultWithEverythingThatChanged(): void
    {
        $this->firstDeploy();
        $this->push(['app/Thing.php', 'db/migrations/2026_01_01_x.sql']);
        file_put_contents($this->dir . '/states', "app|running|healthy|0\nworker|restarting||1\nscheduler|running||0\n");
        $this->deploy();
        [$start, $end] = $this->notices();

        $this->assertSame('start', $start['event']);
        $this->assertSame('success', $end['event']);
        $this->assertSame('4711', $end['reply_to'], 'the result answers the start message');
        $this->assertSame('quick', $end['mode']);
        $this->assertSame('migrations workers', trim($end['plan']));
        $this->assertSame(['2026_01_01_x.sql'], $end['migration']);
        $this->assertSame('2', $end['files']);
        $this->assertSame('1', $end['commits']);
        $this->assertStringEndsWith('|t|change', $end['commit'][0]);
        $this->assertNotSame($end['from'], $end['to']);
        $this->assertSame(['worker|restarting'], $end['problem']);
        $this->assertSame('2', $end['services']);
    }

    public function testAFailedDeployIsReportedWithItsStepAndIsNotRecorded(): void
    {
        $this->firstDeploy();
        $before = (string)file_get_contents($this->server . '/.git/ellsms-deployed-rev');
        $this->push(['db/migrations/2026_01_01_x.sql']);
        file_put_contents($this->dir . '/fail', 'compose exec -T app php cron/db-migrate.php --apply');
        $this->deploy('', 17);
        $notices = $this->notices();
        $this->assertSame(['start', 'failed'], array_column($notices, 'event'));
        $this->assertSame('migrations', $notices[1]['step']);
        $this->assertSame('17', $notices[1]['exit_code']);
        $this->assertSame($before, (string)file_get_contents($this->server . '/.git/ellsms-deployed-rev'));
    }

    public function testAFailedPullIsReported(): void
    {
        $this->firstDeploy();
        $this->sh("cd '{$this->server}' && git remote set-url origin '{$this->dir}/gone.git'");
        $this->deploy('', 1);
        $notices = $this->notices();
        $this->assertSame(['failed'], array_column($notices, 'event'));
        $this->assertSame('pull', $notices[0]['step']);
        $this->assertArrayNotHasKey('to', $notices[0]);
    }

    public function testAMessageThatCannotBeSentNeverStopsTheDeployAndCanBeTurnedOff(): void
    {
        file_put_contents($this->dir . '/notify_exit', '1');
        $this->firstDeploy();
        $this->assertCount(2, $this->notices());

        file_put_contents($this->server . '/.env', "DEPLOY_NOTIFY=0\n", FILE_APPEND);
        $this->deploy();
        $this->assertSame([], $this->notices());
        $this->deploy('--plan');
        $this->assertSame([], $this->notices());
    }

    public function testTheRemotesAccessTokenIsNeverSent(): void
    {
        $this->firstDeploy();
        $this->sh("cd '{$this->server}' && git remote set-url origin 'https://user:ghp_secret@github.com/acme/app.git' && git config url.'{$this->dir}/origin.git'.insteadOf https://user:ghp_secret@github.com/acme/app.git");
        // `git remote get-url` applies insteadOf, so take the expression itself from the script.
        preg_match("/sed -nE '([^']+)'/", (string)file_get_contents($this->server . '/deploy.sh'), $m);
        foreach (['https://user:ghp_secret@github.com/acme/app.git', 'https://github.com/acme/app.git', 'git@github.com:acme/app.git'] as $url) {
            $this->assertSame('acme/app.git', $this->sh('echo ' . escapeshellarg($url) . ' | sed -nE ' . escapeshellarg($m[1])));
        }
        $this->assertSame('', $this->sh("echo https://user:tok@gitlab.com/acme/app.git | sed -nE " . escapeshellarg($m[1])));
        $this->deploy();
        $this->assertStringNotContainsString('ghp_secret', (string)json_encode($this->notices()));
    }
}
