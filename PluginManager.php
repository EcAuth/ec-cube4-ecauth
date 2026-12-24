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
    /** マイページのパスキー画面のルート名 */
    private const PASSKEY_PAGE_ROUTE = 'ecauth_customer_passkey';

    public function enable(array $meta, ContainerInterface $container)
    {
        $this->createConfig($container);
        $this->createPasskeyPage($container);
    }

    public function update(array $meta, ContainerInterface $container)
    {
        $this->createPasskeyPage($container);
    }

    /**
     * 無効化では消さない。店舗が変えたレイアウトを、有効に戻したときにも使うため。
     */
    public function uninstall(array $meta, ContainerInterface $container)
    {
        $entityManager = $container->get('doctrine')->getManager();
        $Page = $entityManager->getRepository(Page::class)->findOneBy(['url' => self::PASSKEY_PAGE_ROUTE]);
        if ($Page) {
            $entityManager->remove($Page);
            $entityManager->flush();
        }
    }

    /**
     * マイページのパスキー画面を、本体のページとして登録する。
     *
     * 登録しないとレイアウトが決まらず、ヘッダーもフッターも出ない（4.2 では表示に失敗する）。
     */
    private function createPasskeyPage(ContainerInterface $container)
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine')->getManager();
        $pageRepository = $entityManager->getRepository(Page::class);
        if ($pageRepository->findOneBy(['url' => self::PASSKEY_PAGE_ROUTE])) {
            return;
        }

        $Page = new Page();
        $Page->setEditType(Page::EDIT_TYPE_DEFAULT);
        $Page->setName('MYページ/パスキー');
        $Page->setUrl(self::PASSKEY_PAGE_ROUTE);
        $Page->setFileName('EcAuthLogin43/Resource/template/front/mypage_passkey');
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
