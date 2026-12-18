<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Cli;

use Staatic\WordPress\Cli\DeleteCommand;
use Staatic\WordPress\Cli\ForgetSftpHostKeyCommand;
use Staatic\WordPress\Cli\MigrateCommand;
use Staatic\WordPress\Cli\PublicationCommand;
use Staatic\WordPress\Cli\PublishCommand;
use Staatic\WordPress\Cli\RedeployCommand;
use Staatic\WordPress\Cli\StatusCommand;
use Staatic\WordPress\Module\ModuleInterface;
use stdClass;
use WP_CLI;

final class RegisterCommands implements ModuleInterface
{
    /**
     * @var DeleteCommand
     */
    private $deleteCommand;

    /**
     * @var MigrateCommand
     */
    private $migrateCommand;

    /**
     * @var PublishCommand
     */
    private $publishCommand;

    /**
     * @var RedeployCommand
     */
    private $redeployCommand;

    /**
     * @var ForgetSftpHostKeyCommand
     */
    private $forgetSftpHostKeyCommand;

    /**
     * @var PublicationCommand
     */
    private $publicationCommand;

    /**
     * @var StatusCommand
     */
    private $statusCommand;

    public const ALIASES = [
        'staatic delete' => 'staatic publication delete',
        'staatic migrate' => 'staatic migration run',
        'staatic publish' => 'staatic publication publish',
        'staatic redeploy' => 'staatic publication redeploy'
    ];

    public function __construct(
        DeleteCommand $deleteCommand,
        MigrateCommand $migrateCommand,
        PublishCommand $publishCommand,
        RedeployCommand $redeployCommand,
        ForgetSftpHostKeyCommand $forgetSftpHostKeyCommand,
        PublicationCommand $publicationCommand,
        StatusCommand $statusCommand
    )
    {
        $this->deleteCommand = $deleteCommand;
        $this->migrateCommand = $migrateCommand;
        $this->publishCommand = $publishCommand;
        $this->redeployCommand = $redeployCommand;
        $this->forgetSftpHostKeyCommand = $forgetSftpHostKeyCommand;
        $this->publicationCommand = $publicationCommand;
        $this->statusCommand = $statusCommand;
    }

    public function hooks(): void
    {
        if (!defined('WP_CLI') || !constant('WP_CLI')) {
            return;
        }
        $renamed = [
            'staatic publication publish' => $this->publishCommand,
            'staatic publication redeploy' => $this->redeployCommand,
            'staatic publication delete' => $this->deleteCommand,
            'staatic migration run' => $this->migrateCommand
        ];
        WP_CLI::add_command('staatic status', $this->statusCommand);
        WP_CLI::add_command('staatic publication', new stdClass(), [
            'shortdesc' => 'Publishes the site and manages its publications.'
        ]);
        WP_CLI::add_command('staatic migration', new stdClass(), [
            'shortdesc' => 'Runs and shows the Staatic database migrations.'
        ]);
        foreach ($renamed as $name => $command) {
            WP_CLI::add_command($name, $command);
        }
        WP_CLI::add_command('staatic publication list', [$this->publicationCommand, 'list']);
        WP_CLI::add_command('staatic publication get', [$this->publicationCommand, 'get']);
        WP_CLI::add_command('staatic migration status', [$this->migrateCommand, 'status']);
        WP_CLI::add_command('staatic forget-sftp-host-key', $this->forgetSftpHostKeyCommand);
        foreach (self::ALIASES as $alias => $name) {
            WP_CLI::add_command($alias, $renamed[$name], self::aliasArgs($alias));
            WP_CLI::add_hook("before_invoke:{$alias}", static function () use ($name) {
                return WP_CLI::warning("This command is deprecated. Use `wp {$name}` instead.");
            });
        }
    }

    /**
     * @param string $alias
     */
    public static function aliasArgs($alias): array
    {
        return [
            'shortdesc' => sprintf('Deprecated. Use `wp %s` instead.', self::ALIASES[$alias])
        ];
    }
}
