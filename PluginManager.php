<?php

namespace Plugin\EcAuthLogin40;

use Doctrine\DBAL\Schema\Comparator;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Layout;
use Eccube\Entity\Page;
use Eccube\Entity\PageLayout;
use Eccube\Plugin\AbstractPluginManager;
use Plugin\EcAuthLogin40\Entity\Config;
use Symfony\Component\DependencyInjection\ContainerInterface;

class PluginManager extends AbstractPluginManager
{
    /**
     * 本体のページとして登録する、店舗の画面。ルート名 => [ページ名, テンプレート]
     *
     * 登録しないとレイアウトが決まらず、ヘッダーもフッターも出ない。
     */
    private const PAGES = [
        'ecauth_customer_passkey' => ['MYページ/パスキー', 'EcAuthLogin40/Resource/template/front/mypage_passkey'],
        'ecauth_customer_passkey_setup' => ['MYページ/パスキーの設定', 'EcAuthLogin40/Resource/template/front/mypage_passkey_setup'],
    ];

    /**
     * 1.1.2 の後に設定のテーブル（Entity\Config）へ足した列
     */
    private const CONFIG_COLUMNS = ['front_client_id', 'front_client_secret', 'front_subject_client_id'];

    public function enable(array $meta, ContainerInterface $container)
    {
        $this->createConfig($container);
        $this->createPages($container);
    }

    public function update(array $meta, ContainerInterface $container)
    {
        $this->addConfigColumns($container);
        $this->createPages($container);
    }

    /**
     * 無効化では消さない。店舗が変えたレイアウトを、有効に戻したときにも使うため。
     */
    public function uninstall(array $meta, ContainerInterface $container)
    {
        $entityManager = $container->get('doctrine')->getManager();
        foreach (array_keys(self::PAGES) as $route) {
            $Page = $entityManager->getRepository(Page::class)->findOneBy(['url' => $route]);
            if ($Page) {
                $entityManager->remove($Page);
            }
        }
        $entityManager->flush();
    }

    /**
     * 4.1 の本体は、更新前の Config クラスを読み込んだままスキーマを更新するので、列が足されない。
     * 列が無いままだと、更新した直後から店舗の画面が 500 になる。
     */
    private function addConfigColumns(ContainerInterface $container)
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine')->getManager();
        $schemaManager = $entityManager->getConnection()->getSchemaManager();
        $current = $schemaManager->listTableDetails('plg_ecauth_login40_config');
        $expected = clone $current;
        foreach (self::CONFIG_COLUMNS as $name) {
            if (!$expected->hasColumn($name)) {
                $expected->addColumn($name, 'string', ['length' => 255, 'notnull' => false]);
            }
        }

        $diff = (new Comparator())->diffTable($current, $expected);
        if ($diff) {
            $schemaManager->alterTable($diff);
        }
    }

    private function createPages(ContainerInterface $container)
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine')->getManager();
        $pageRepository = $entityManager->getRepository(Page::class);
        foreach (self::PAGES as $route => [$name, $fileName]) {
            if ($pageRepository->findOneBy(['url' => $route])) {
                continue;
            }

            $Page = new Page();
            $Page->setEditType(Page::EDIT_TYPE_DEFAULT);
            $Page->setName($name);
            $Page->setUrl($route);
            $Page->setFileName($fileName);
            $Page->setMetaRobots('noindex');
            $entityManager->persist($Page);
            $entityManager->flush();

            foreach ($this->findMypageLayouts($entityManager) as $Layout) {
                $PageLayout = new PageLayout();
                $PageLayout->setPage($Page)
                    ->setPageId($Page->getId())
                    ->setLayout($Layout)
                    ->setLayoutId($Layout->getId())
                    ->setSortNo(0);
                $entityManager->persist($PageLayout);
            }
            $entityManager->flush();
        }
    }

    /**
     * @return Layout[] マイページのトップと同じレイアウト。設定が無ければ下層ページ用
     */
    private function findMypageLayouts(EntityManagerInterface $entityManager): array
    {
        $Mypage = $entityManager->getRepository(Page::class)->findOneBy(['url' => 'mypage']);
        $PageLayouts = $Mypage
            ? $entityManager->getRepository(PageLayout::class)->findBy(['page_id' => $Mypage->getId()])
            : [];
        $Layouts = array_map(static function (PageLayout $PageLayout) {
            return $PageLayout->getLayout();
        }, $PageLayouts);

        return array_filter(
            $Layouts ?: [$entityManager->find(Layout::class, Layout::DEFAULT_LAYOUT_UNDERLAYER_PAGE)]
        );
    }

    private function createConfig(ContainerInterface $container)
    {
        $entityManager = $container->get('doctrine')->getManager();
        $Config = $entityManager->find(Config::class, 1);
        if ($Config) {
            return;
        }

        $Config = new Config();
        $entityManager->persist($Config);
        $entityManager->flush();
    }
}
