<?php

namespace App\Form;

use App\Validator\SafeTarget;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @extends AbstractType<array{target?: string}>
 */
final class LinkType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('target', TextType::class, [
            'label' => 'Adresse à raccourcir',
            // Le formulaire ne retire pas les espaces autour de l'adresse : SafeTarget les voit et les refuse.
            'trim' => false,
            'attr' => ['placeholder' => 'https://', 'autocomplete' => 'off', 'inputmode' => 'url', 'spellcheck' => 'false'],
            'constraints' => [
                new NotBlank(message: 'Saisissez l\'adresse à raccourcir.'),
                new SafeTarget(),
            ],
        ]);
    }
}
