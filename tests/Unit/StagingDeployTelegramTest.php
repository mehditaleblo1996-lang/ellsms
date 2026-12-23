<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** ops/staging/stage.sh deploy-telegram: takes only the bot and chat out of the newest dump. */
final class StagingDeployTelegramTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ellsms_stage_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/bin', 0777, true);
        mkdir($this->dir . '/ops/staging', 0777, true);
        mkdir($this->dir . '/storage/backups/stage-db', 0777, true);
        copy(dirname(__DIR__, 2) . '/ops/staging/stage.sh', $this->dir . '/ops/staging/stage.sh');
        file_put_contents($this->dir . '/bin/docker', "#!/usr/bin/env bash\ncat > '{$this->dir}/sql'\n");
        chmod($this->dir . '/bin/docker', 0755);
        file_put_contents($this->dir . '/.env', "APP_ENV=staging\nBACKEND_DB_NAME=ellsms_stage\nBACKEND_DB_USER=u\nBACKEND_DB_PASS=p\nBACKEND_DB_HOST=mysql\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{0: string, 1: ?string} the output and the SQL given to staging's MySQL */
    private function seed(string $dump): array
    {
        file_put_contents($this->dir . '/storage/backups/stage-db/ellsms.sql.gz', gzencode($dump));
        exec("PATH='{$this->dir}/bin':\$PATH PROD_DIR=/nonexistent bash '{$this->dir}/ops/staging/stage.sh' deploy-telegram 2>&1", $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        return [implode("\n", $out), is_file($this->dir . '/sql') ? (string)file_get_contents($this->dir . '/sql') : null];
    }

    public function testTheBotAndChatAreKeptUnderTheDeployNames(): void
    {
        [$out, $sql] = $this->seed("INSERT INTO `other` VALUES ('telegram_chat_id','999');\n"
            . "INSERT INTO `ellsms_settings` VALUES ('api_base_url','https://x'),('telegram_bot_token','12:Ab_c-D'),('telegram_chat_id','-1005'),('telegram_webhook_secret','s3cret');\n");
        $this->assertSame("INSERT INTO ellsms_settings (skey, svalue) VALUES ('deploy_telegram_bot_token','12:Ab_c-D'),('deploy_telegram_chat_id','-1005')"
            . " ON DUPLICATE KEY UPDATE svalue = svalue;\n", $sql);
        $this->assertStringNotContainsString('12:Ab_c-D', $out, 'the token is never printed');
    }

    public function testADumpWithoutThemChangesNothing(): void
    {
        [$out, $sql] = $this->seed("INSERT INTO `ellsms_settings` VALUES ('telegram_bot_token',''),('telegram_chat_id','1\\'); DROP TABLE x;');\n");
        $this->assertNull($sql);
        $this->assertStringContainsString('has no Telegram settings', $out);
    }
}
