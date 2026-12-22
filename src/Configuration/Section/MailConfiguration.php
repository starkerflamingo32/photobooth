<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Enum\MailSecurityTypeEnum;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class MailConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('mail'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->booleanNode('send_all_later')->defaultValue(false)->end()
                // Booth (FSD §8d, FR-8d.3): attach the original from data/tmp/ as well
                ->booleanNode('attach_original')->defaultValue(true)->end()
                // Booth (FSD §8e, FR-8e.7, FR-8e.8): the photo view after a sent mail
                ->booleanNode('back_to_photo')->defaultValue(true)->end()
                ->booleanNode('hide_mail_button')->defaultValue(true)->end()
                ->booleanNode('virtualKeyboard')->defaultValue(false)->end()
                ->enumNode('keyboardLayout')
                    ->values(['azerty', 'qwerty', 'qwertz'])
                    ->defaultValue('qwerty')
                    ->end()
                ->scalarNode('subject')->defaultValue('')->end()
                ->scalarNode('text')->defaultValue('')->end()
                ->scalarNode('alt_text')->defaultValue('')->end()
                ->booleanNode('is_html')->defaultValue(false)->end()
                ->scalarNode('host')->defaultValue('smtp.example.com')->end()
                ->scalarNode('username')->defaultValue('photobooth@example.com')->end()
                ->scalarNode('password')->defaultValue('yourpassword')->end()
                ->scalarNode('fromAddress')->defaultValue('photobooth@example.com')->end()
                ->scalarNode('fromName')->defaultValue('Photobooth')->end()
                ->scalarNode('file')->defaultValue('mail-adresses')->end()
                ->enumNode('secure')
                    ->values(MailSecurityTypeEnum::cases())
                    ->defaultValue(MailSecurityTypeEnum::TLS)
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if (is_string($value)) {
                                $value = MailSecurityTypeEnum::from($value);
                            }
                            return $value;
                        })
                        ->end()
                    ->end()
                ->integerNode('port')
                    ->defaultValue(587)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                // Booth (FSD §8e, FR-8e.10): backup SMTP account for the guest photo mail.
                ->booleanNode('backup_account')->defaultValue(false)->end()
                ->scalarNode('backup_host')->defaultValue('')->end()
                ->integerNode('backup_port')
                    ->defaultValue(587)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->enumNode('backup_secure')
                    ->values(MailSecurityTypeEnum::cases())
                    ->defaultValue(MailSecurityTypeEnum::TLS)
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if (is_string($value)) {
                                $value = MailSecurityTypeEnum::from($value);
                            }
                            return $value;
                        })
                        ->end()
                    ->end()
                ->scalarNode('backup_username')->defaultValue('')->end()
                ->scalarNode('backup_password')->defaultValue('')->end()
                ->scalarNode('backup_fromAddress')->defaultValue('')->end()
                // Booth (FSD §8c, FR-8c.28, FR-8c.35): own SMTP account for the
                // admin mails (printer alerts, booth-mode test mail) and their recipient.
                ->booleanNode('admin_account')->defaultValue(false)->end()
                ->scalarNode('admin_host')->defaultValue('')->end()
                ->integerNode('admin_port')
                    ->defaultValue(587)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->enumNode('admin_secure')
                    ->values(MailSecurityTypeEnum::cases())
                    ->defaultValue(MailSecurityTypeEnum::TLS)
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if (is_string($value)) {
                                $value = MailSecurityTypeEnum::from($value);
                            }
                            return $value;
                        })
                        ->end()
                    ->end()
                ->scalarNode('admin_username')->defaultValue('')->end()
                ->scalarNode('admin_password')->defaultValue('')->end()
                ->scalarNode('admin_fromAddress')->defaultValue('')->end()
                ->scalarNode('admin_to')->defaultValue('')->end()
            ->end();
    }
}
