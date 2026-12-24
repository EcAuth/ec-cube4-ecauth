<?php

namespace Plugin\EcAuthLogin43\Command;

use Plugin\EcAuthLogin43\Service\CustomerSyncSender;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * まだ EcAuth に伝えていない会員の退会・削除・メールアドレスの変更を、すべて送る。
 */
class SyncCustomersCommand extends Command
{
    protected static $defaultName = 'ecauth:customer:sync';

    /**
     * @var CustomerSyncSender
     */
    private $sender;

    public function __construct(CustomerSyncSender $sender)
    {
        parent::__construct();
        $this->sender = $sender;
    }

    protected function configure(): void
    {
        $this->setDescription('EcAuth に未送信の会員の退会・削除・メールアドレスの変更を送る');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pending = $this->sender->countPending();
        $result = $pending === 0 ? ['processed' => 0, 'failed' => false] : $this->sender->send($pending, true);
        $remaining = $this->sender->countPending();
        if ($result['failed']) {
            $io->error(sprintf('送信に失敗しました。未送信: %d 件。原因はログを確認してください。', $remaining));

            return 1;
        }
        $io->success(sprintf('%d 件を処理しました。未送信: %d 件', $result['processed'], $remaining));

        return 0;
    }
}
