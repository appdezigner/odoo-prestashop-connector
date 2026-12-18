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

use AppDezigner\ConnectorCore\Sync\SyncRunner;
use AppDezigner\ConnectorCore\SyncSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class OptionsType extends AbstractType
{
    public const CHANNEL_LABELS = [
        SyncRunner::ORDERS => 'Orders',
        SyncRunner::CATEGORIES => 'Categories',
        SyncRunner::PRODUCTS => 'Products',
        SyncRunner::STOCK => 'Stock',
        SyncRunner::SHIPMENTS => 'Shipments',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('stock_field', ChoiceType::class, [
                'label' => 'Stock to publish',
                'choices' => [
                    'Available: on hand minus reserved (free_qty)' => SyncSettings::STOCK_FREE,
                    'On hand (qty_available)' => SyncSettings::STOCK_ON_HAND,
                ],
            ])
            ->add('confirm_orders', ChoiceType::class, [
                'label' => 'Orders arrive in Odoo as',
                'choices' => ['Confirmed sales orders' => true, 'Quotations' => false],
            ])
            ->add('descriptions', CheckboxType::class, [
                'label' => 'Update product descriptions from Odoo (an empty description in Odoo never erases yours)',
                'required' => false,
            ])
            ->add('new_active', CheckboxType::class, ['label' => 'Publish new products immediately', 'required' => false])
            ->add('debug', CheckboxType::class, ['label' => 'Debug mode: log every call to Odoo', 'required' => false]);

        foreach (self::CHANNEL_LABELS as $channel => $label) {
            $builder->add('interval_' . $channel, IntegerType::class, [
                'label' => $label,
                'attr' => ['min' => 0, 'max' => 1440],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => 'Modules.Odooconnector.Admin']);
    }
}
