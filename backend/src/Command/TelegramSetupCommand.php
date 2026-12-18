<?php

declare(strict_types=1);

namespace App\Command;

use App\Controller\TelegramWebhookController;
use App\Engine\TelegramBot;
use App\Service\TelegramClient;
use App\Support\Env;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Points the configured bot at this server: webhook (with secret token), WebApp menu button, commands.
 * Run once after a deploy:  bin/console oracul:telegram-setup
 */
#[AsCommand(name: 'oracul:telegram-setup', description: 'Set the Telegram webhook, menu button and commands of the bot')]
final class TelegramSetupCommand extends Command
{
    public function __construct(
        private readonly TelegramClient $telegram,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('info', null, InputOption::VALUE_NONE, 'Only print getWebhookInfo');
        $this->addOption('avatar', null, InputOption::VALUE_REQUIRED, 'JPEG file to set as the bot profile photo', '');
        $this->addOption('profile-only', null, InputOption::VALUE_NONE, 'Only set name, descriptions and the avatar (skip webhook, menu, commands)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('info')) {
            $output->writeln((string) json_encode($this->telegram->call('getWebhookInfo'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        if ($input->getOption('profile-only')) {
            return $this->setupProfile($input, $output);
        }

        $base = Env::publicUrl();
        if (!str_starts_with($base, 'https://')) {
            $output->writeln('<error>ORACUL_PUBLIC_URL must be an https:// URL (Telegram webhooks need HTTPS). Now: ' . $base . '</error>');

            return Command::FAILURE;
        }

        $this->telegram->call('setWebhook', [
            'url' => $base . '/api/telegram/webhook',
            'secret_token' => TelegramWebhookController::secretToken(),
            'allowed_updates' => ['message', 'callback_query'],
            'drop_pending_updates' => false,
            'max_connections' => 10,
        ]);
        $output->writeln('webhook → ' . $base . '/api/telegram/webhook');

        $this->telegram->call('setChatMenuButton', [
            'menu_button' => ['type' => 'web_app', 'text' => '🔮 Оракул', 'web_app' => ['url' => $base . '/']],
        ]);
        $output->writeln('menu button → ' . $base . '/');

        $this->telegram->call('setMyCommands', [
            'commands' => [
                ['command' => 'start', 'description' => 'Что это и как начать'],
                ['command' => 'login', 'description' => 'Ссылка для входа с компьютера'],
                ['command' => 'stop', 'description' => 'Остановить обсуждение в этой теме'],
            ],
        ]);
        $output->writeln('commands: /start /login /stop');

        if ($this->setupProfile($input, $output) !== Command::SUCCESS) {
            return Command::FAILURE;
        }

        $output->writeln((string) json_encode($this->telegram->call('getWebhookInfo'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    /**
     * Bot name, descriptions (with the GitHub link) and, when --avatar is given, the profile photo.
     */
    private function setupProfile(InputInterface $input, OutputInterface $output): int
    {
        $github = TelegramBot::githubUrl();
        $this->telegram->call('setMyName', ['name' => 'Оракул · Совет личностей']);
        $this->telegram->call('setMyShortDescription', [
            // Telegram limit: 120 characters
            'short_description' => mb_substr('🔮 Сократ, Джобс, Наполеон и Кюри спорят над вашим вопросом. Открытый код: ' . preg_replace('#^https://#', '', $github), 0, 120),
        ]);
        $this->telegram->call('setMyDescription', [
            'description' => "🔮 Оракул сажает за один стол великих людей — философов, учёных, правителей, предпринимателей, писателей.\n\n"
                . "Каждого ведёт своя нейросеть с доступом в интернет. Вы задаёте вопрос — они высказываются, спорят, перебивают друг друга, подводят итоги, а Оракул выносит вердикт. Текстом и голосом, в отдельной теме на каждый совет.\n\n"
                . "⭐ Открытый проект — разверните свою копию: " . $github,
        ]);
        $output->writeln('name, description, short description → set (GitHub: ' . $github . ')');

        $avatar = (string) $input->getOption('avatar');
        if ($avatar !== '') {
            if (!is_file($avatar)) {
                $output->writeln('<error>Avatar file not found: ' . $avatar . '</error>');

                return Command::FAILURE;
            }
            $this->telegram->call('setMyProfilePhoto', [
                'photo' => ['type' => 'static', 'photo' => 'attach://avatar'],
                'avatar' => new \CURLFile($avatar, 'image/jpeg', 'avatar.jpg'),
            ], 60);
            $output->writeln('profile photo → ' . $avatar);
        }

        return Command::SUCCESS;
    }
}
