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
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * One drop-down per PrestaShop record, filled with Odoo records.
 * Choices are "id => label" so that two records may share a label.
 */
final class MappingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ([
            'tax_rule_' => [$options['tax_rules'], $options['odoo_taxes']],
            'tax_' => [$options['taxes'], $options['odoo_taxes']],
            'carrier_' => [$options['carriers'], $options['odoo_services']],
        ] as $prefix => [$records, $choices]) {
            foreach ($records as $id => $label) {
                $this->addChoice($builder, $prefix . $id, (string) $label, $choices);
            }
        }
        $this->addChoice($builder, 'zero_tax', 'Odoo tax for lines without tax (optional)', $options['odoo_taxes']);
        $this->addChoice($builder, 'discount_product', 'Odoo product for discounts', $options['odoo_services']);
        $this->addChoice($builder, 'wrapping_product', 'Odoo product for gift wrapping (optional)', $options['odoo_services']);

        $states = $options['states'];
        $builder
            ->add('export_states', ChoiceType::class, [
                'label' => 'Statuses that send the order to Odoo',
                'choices' => array_keys($states),
                'choice_label' => static fn (int $id): string => $states[$id],
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
            ])
            ->add('shipped_state', ChoiceType::class, [
                'label' => 'Status to set when Odoo validates the delivery',
                'choices' => array_keys($states),
                'choice_label' => static fn (int $id): string => $states[$id],
                'choice_translation_domain' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['tax_rules', 'taxes', 'carriers', 'states', 'odoo_taxes', 'odoo_services']);
        $resolver->setDefaults(['translation_domain' => 'Modules.Odooconnector.Admin']);
    }

    /**
     * @param array<int, string> $choices
     */
    private function addChoice(FormBuilderInterface $builder, string $name, string $label, array $choices): void
    {
        $builder->add($name, ChoiceType::class, [
            'label' => $label,
            'required' => false,
            'placeholder' => '—',
            'choices' => array_keys($choices),
            'choice_label' => static fn (int $id): string => $choices[$id],
            'choice_translation_domain' => false,
        ]);
    }
}
