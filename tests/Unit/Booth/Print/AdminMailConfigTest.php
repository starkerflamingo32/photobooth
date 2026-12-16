<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\MailSecurityTypeEnum;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

/**
 * FR-8c.28, FR-8c.35: a fresh configuration has the admin mail account
 * switched off, port 587, encryption tls and every text setting empty (the
 * "fresh config" half of T-8c-au; the e2e test checks the admin panel).
 */
final class AdminMailConfigTest extends TestCase
{
    public function testFreshDefaults(): void
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
        $mail = $config['mail'];
        $this->assertFalse($mail['admin_account']);
        $this->assertSame(587, $mail['admin_port']);
        $this->assertSame(MailSecurityTypeEnum::TLS, $mail['admin_secure']);
        foreach (['admin_host', 'admin_username', 'admin_password', 'admin_fromAddress', 'admin_to'] as $key) {
            $this->assertSame('', $mail[$key], $key);
        }
    }
}
