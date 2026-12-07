<?php

namespace NyroDev\UtilityBundle\Form\Extension;

use NyroDev\UtilityBundle\Form\Type\DummyCaptchaType;
use NyroDev\UtilityBundle\Services\AntiSpamService;
use Stringable;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Blank;

/**
 * Add the "antispam" option to forms.
 *
 * Usage: $this->createForm(ContactType::class, null, ['antispam' => true]) or ['antispam' => 'profileName']
 * Adds a honeypot field and a token field, and checks the submission on POST_SUBMIT.
 */
class AntiSpamExtension extends AbstractTypeExtension
{
    public function __construct(
        private readonly AntiSpamService $antiSpamService,
    ) {
    }

    public static function getExtendedTypes(): iterable
    {
        return [
            FormType::class,
        ];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefault('antispam', false)
            ->setAllowedTypes('antispam', ['bool', 'string'])
            ->setInfo('antispam', 'Enable antispam on the form: true to use the default profile, or a profile name.')
            ->setNormalizer('antispam', function (Options $options, bool|string $value): ?string {
                if (false === $value) {
                    return null;
                }

                $profile = true === $value ? AntiSpamService::DEFAULT_PROFILE : $value;
                if (!$this->antiSpamService->hasProfile($profile)) {
                    throw new InvalidOptionsException(sprintf('Antispam profile "%s" does not exist.', $profile));
                }

                return $profile;
            });
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $profile = $options['antispam'];
        if (!$profile) {
            return;
        }

        $honeypotFieldName = $this->antiSpamService->getHoneypotFieldName();
        $fieldName = $this->antiSpamService->getFieldName();

        if (!$builder->has($honeypotFieldName)) {
            $builder->add($honeypotFieldName, DummyCaptchaType::class, [
                'mapped' => false,
                'required' => false,
                'attr' => [
                    'tabindex' => '-1',
                    'autocomplete' => 'off',
                ],
                'constraints' => [
                    new Blank(),
                ],
            ]);
        }

        $builder->add($fieldName, HiddenType::class, [
            'mapped' => false,
            'required' => false,
            'data' => '',
            'attr' => [
                AntiSpamService::TOKEN_ATTRIBUTE => $this->antiSpamService->generateToken(),
            ],
        ]);

        // High priority to run before validation
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($profile, $fieldName, $honeypotFieldName) {
            $form = $event->getForm();

            $token = $form->get($fieldName)->getData();
            $reason = $this->antiSpamService->check(
                $profile,
                is_scalar($token) ? (string) $token : '',
                $form->has($honeypotFieldName) && $form->get($honeypotFieldName)->getData(),
                $this->getFormData($form, [$fieldName, $honeypotFieldName]),
            );

            if (!$reason) {
                return;
            }

            if (AntiSpamService::MODE_FORM_ERROR === $this->antiSpamService->getRejectMode($profile)) {
                $form->addError(new FormError($this->antiSpamService->getRejectMessage($profile)));

                return;
            }

            throw $this->antiSpamService->createException($profile, $reason);
        }, 10);
    }

    /**
     * Flatten the submitted scalar data, indexed by field name (first occurrence wins for nested fields).
     */
    private function getFormData(FormInterface $form, array $ignore, array $data = []): array
    {
        foreach ($form->all() as $name => $child) {
            if (in_array($name, $ignore, true) || isset($data[$name])) {
                continue;
            }

            $value = $child->getData();
            if (is_scalar($value) || $value instanceof Stringable) {
                $data[$name] = (string) $value;
            } elseif ($child->getConfig()->getCompound() && $child->count()) {
                $data = $this->getFormData($child, $ignore, $data);
            }
        }

        return $data;
    }
}
