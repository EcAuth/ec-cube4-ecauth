<?php

namespace Plugin\EcAuthLogin43\Form\Type\Front;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * 会員登録画面の「パスワードを決めずに、パスキーで登録する」。
 *
 * 本体の入力画面と確認画面は、auto_render の項目をフォームの中に出力する。
 */
class PasskeySignupType extends AbstractType
{
    public const NAME = 'ecauth_passkey_signup';

    /** @var string */
    private $assetVersion;

    public function __construct(string $ecauth_auth_js_version)
    {
        $this->assetVersion = $ecauth_auth_js_version;
    }

    /**
     * サーバーで作ったパスワードを画面に出さない。確認画面は、入力された値を hidden で持つため。
     */
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        // フォームのテーマからは、画面のテンプレートに渡した値が見えない
        $view->vars['ecauth_asset_version'] = $this->assetVersion;
        if ($form->getData() !== true || !isset($view->parent->children['plain_password'])) {
            return;
        }
        $password = $view->parent->children['plain_password'];
        foreach (array_merge([$password], $password->children) as $field) {
            $field->vars['value'] = '';
            $field->vars['data'] = null;
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'ecauth_login43.front.entry.label',
            'required' => false,
            'mapped' => false,
            'eccube_form_options' => [
                'auto_render' => true,
                'form_theme' => '@EcAuthLogin43/front/entry_passkey.twig',
            ],
        ]);
    }

    public function getParent(): string
    {
        return CheckboxType::class;
    }

    public function getBlockPrefix(): string
    {
        return self::NAME;
    }
}
