<?php

namespace Plugin\EcAuthLogin43\Form\Type\Admin;

use Plugin\EcAuthLogin43\Entity\Config;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Url;

class ConfigType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        $builder
            ->add('ecauth_base_url', TextType::class, [
                'required' => false,
                'constraints' => [
                    new Url(['protocols' => ['https', 'http']]),
                ],
            ])
            ->add('client_id', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                ],
            ])
            ->add('client_secret', PasswordType::class, [
                'required' => false,
                'mapped' => false,
            ])
            ->add('rp_id', TextType::class, [
                'required' => false,
            ])
            ->add('front_client_id', TextType::class, [
                'required' => false,
                'constraints' => [
                    new Length(['max' => 255]),
                ],
            ])
            ->add('front_client_secret', PasswordType::class, [
                'required' => false,
                'mapped' => false,
                'constraints' => [
                    new Length(['max' => 255]),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => Config::class,
        ]);
    }
}
