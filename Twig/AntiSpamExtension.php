<?php

namespace NyroDev\UtilityBundle\Twig;

use NyroDev\UtilityBundle\Services\AntiSpamService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class AntiSpamExtension extends AbstractExtension
{
    public function __construct(
        private readonly AntiSpamService $antiSpamService,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('nyrodev_antispam_field', [$this->antiSpamService, 'renderField'], ['is_safe' => ['html']]),
            new TwigFunction('nyrodev_antispam_token', [$this->antiSpamService, 'generateToken']),
        ];
    }
}
