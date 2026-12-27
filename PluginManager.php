<?php

namespace Plugin\EcAuthLogin43;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Layout;
use Eccube\Entity\Page;
use Eccube\Entity\PageLayout;
use Eccube\Plugin\AbstractPluginManager;
use Plugin\EcAuthLogin43\Entity\Config;
use Psr\Container\ContainerInterface;

class PluginManager extends AbstractPluginManager
{
    /**
     * 本体のページとして登録する、店舗の画面。ルート名 => [ページ名, テンプレート]
     *
     * 登録しないとレイアウトが決まらず、ヘッダーもフッターも出ない（4.2 では表示に失敗する）。
     */
    private const PAGES = [
        'ecauth_customer_passkey' => ['MYページ/パスキー', 'EcAuthLogin43/Resource/template/front/mypage_passkey'],
        'ecauth_customer_passkey_setup' => ['MYページ/パスキーの設定', 'EcAuthLogin43/Resource/template/front/mypage_passkey_setup'],
    ];

    public function enable(array $meta, ContainerInterface $container)
    {
        $this->createConfig($container);
        $this->createPages($container);
    }

    public function update(array $meta, ContainerInterface $container)
    {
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
            $Layouts ?: [$entityManager->find(Layout::class, Layout::DEFAULT_LAYOUT_UNDERLAYER_PAGE)],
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
