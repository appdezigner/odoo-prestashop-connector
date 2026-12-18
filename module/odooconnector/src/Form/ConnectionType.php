<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class ConnectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('url', TextType::class, [
                'label' => 'Odoo URL',
                'attr' => ['placeholder' => 'https://mycompany.odoo.com'],
            ])
            ->add('database', TextType::class, ['label' => 'Database'])
            ->add('login', TextType::class, ['label' => 'Login of the integration user'])
            ->add('api_key', PasswordType::class, [
                'label' => 'API key',
                'required' => !$options['has_key'],
                'attr' => [
                    'autocomplete' => 'new-password',
                    'placeholder' => $options['has_key'] ? '••••••••••••' : '',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['has_key' => false, 'translation_domain' => 'Modules.Odooconnector.Admin']);
    }
}
