<?php

namespace NyroDev\UtilityBundle\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use NyroDev\UtilityBundle\Exception\AntiSpamException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Templating\Helper\HelperInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Simple anti-bot protection for public forms:
 * - honeypot field
 * - signed timestamp token, injected by JS on submit after a real user interaction (min delay + max age)
 * - rate limit per IP
 * - detection of randomly generated content (gibberish).
 *
 * Every check is configured by profile, see nyro_dev_utility.antispam configuration.
 */
class AntiSpamService implements HelperInterface
{
    public const DEFAULT_PROFILE = 'default';

    public const MODE_EXCEPTION = 'exception';
    public const MODE_FORM_ERROR = 'form_error';

    public const TOKEN_ATTRIBUTE = 'data-antispam-token';

    public const PROFILE_DEFAULTS = [
        'min_delay' => 3,
        'max_age' => 86400,
        'rate_limit' => 5,
        'rate_window' => 3600,
        'reject' => [
            'mode' => self::MODE_EXCEPTION,
            'status_code' => 406,
            'message' => 'nyrodev.antispam.rejected',
        ],
        'gibberish' => [
            'enabled' => true,
            'threshold' => 2,
            // Fields that should never contain a digit
            'no_digit' => ['name', 'firstname', 'lastname', 'city'],
            // Fields that should not look like a random token (ie: "uMizuxE6NI", "TavRoLEVFF")
            'random_token' => ['name', 'firstname', 'lastname', 'city'],
            // Fields that should contain a space from the given length
            'must_contain_space' => [
                'address' => 6,
                'message' => 20,
            ],
            // Fields that should match the given regex, when not empty
            'regex' => [],
        ],
    ];

    private array $resolvedProfiles = [];

    private string $charset = 'UTF-8';

    public function __construct(
        private readonly string $secret,
        private readonly CacheItemPoolInterface $cache,
        private readonly RequestStack $requestStack,
        private readonly string $fieldName = '_fts',
        private readonly string $honeypotFieldName = 'dummytcha',
        private readonly array $profiles = [],
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function getName(): string
    {
        return 'nyrodev_antispam';
    }

    public function setCharset(string $charset): void
    {
        $this->charset = $charset;
    }

    public function getCharset(): string
    {
        return $this->charset;
    }

    /**
     * Name of the hidden field which receives the signed token.
     */
    public function getFieldName(): string
    {
        return $this->fieldName;
    }

    /**
     * Name of the honeypot field added to Symfony forms.
     */
    public function getHoneypotFieldName(): string
    {
        return $this->honeypotFieldName;
    }

    public function hasProfile(string $profile): bool
    {
        return self::DEFAULT_PROFILE === $profile || isset($this->profiles[$profile]);
    }

    /**
     * Get the profile configuration: bundle defaults, overridden by "default" profile, overridden by the given profile.
     */
    public function getProfile(string $profile = self::DEFAULT_PROFILE): array
    {
        if (!isset($this->resolvedProfiles[$profile])) {
            if (!$this->hasProfile($profile)) {
                throw new InvalidArgumentException(sprintf('Antispam profile "%s" does not exist. Available profiles: %s', $profile, implode(', ', array_unique(array_merge([self::DEFAULT_PROFILE], array_keys($this->profiles))))));
            }

            $resolved = self::PROFILE_DEFAULTS;
            foreach (array_unique([self::DEFAULT_PROFILE, $profile]) as $name) {
                foreach ($this->profiles[$name] ?? [] as $key => $value) {
                    $resolved[$key] = is_array($value) && isset($resolved[$key]) && is_array($resolved[$key])
                        ? array_replace($resolved[$key], $value)
                        : $value;
                }
            }
            $this->resolvedProfiles[$profile] = $resolved;
        }

        return $this->resolvedProfiles[$profile];
    }

    public function generateToken(): string
    {
        $time = (string) time();

        return $time.'.'.$this->sign($time);
    }

    /**
     * Render the hidden token field, to be used in a raw HTML form (the JS will fill it on submit).
     */
    public function renderField(): string
    {
        return sprintf(
            '<input type="hidden" name="%s" value="" %s="%s" />',
            htmlspecialchars($this->fieldName, ENT_QUOTES, $this->charset),
            self::TOKEN_ATTRIBUTE,
            htmlspecialchars($this->generateToken(), ENT_QUOTES, $this->charset),
        );
    }

    /**
     * Run all checks of the profile and return the rejection reason, or null if the request seems legit.
     * Rejections are logged.
     *
     * @param string|null $token          Token submitted. If null, will be read from the request using the configured field name
     * @param bool        $honeypotFilled Indicates if the honeypot field was filled
     * @param array|null  $data           Submitted data to check for gibberish (field name => value). Null to skip gibberish check
     */
    public function check(string $profile = self::DEFAULT_PROFILE, ?string $token = null, bool $honeypotFilled = false, ?array $data = null, ?Request $request = null): ?string
    {
        $request ??= $this->requestStack->getCurrentRequest();
        $config = $this->getProfile($profile);

        if (null === $token && $request) {
            $value = $request->request->all()[$this->fieldName] ?? null;
            $token = is_scalar($value) ? (string) $value : null;
        }

        $reason = $this->checkHuman($config, $profile, $token, $honeypotFilled, $request);
        if (!$reason && null !== $data) {
            $reason = $this->checkGibberish($config, $data);
        }

        if ($reason) {
            $this->logger->warning('Antispam reject', [
                'profile' => $profile,
                'reason' => $reason,
                'ip' => $request?->getClientIp(),
                'userAgent' => $request?->headers->get('User-Agent'),
                'uri' => $request?->getRequestUri(),
            ]);
        }

        return $reason;
    }

    /**
     * Same as check, but throws an exception when the request is identified as spam.
     *
     * @throws AntiSpamException
     */
    public function assert(string $profile = self::DEFAULT_PROFILE, ?string $token = null, bool $honeypotFilled = false, ?array $data = null, ?Request $request = null): void
    {
        $reason = $this->check($profile, $token, $honeypotFilled, $data, $request);
        if ($reason) {
            throw $this->createException($profile, $reason);
        }
    }

    public function getRejectMode(string $profile = self::DEFAULT_PROFILE): string
    {
        return $this->getProfile($profile)['reject']['mode'];
    }

    /**
     * Rejection message, translated if a translator is available.
     */
    public function getRejectMessage(string $profile = self::DEFAULT_PROFILE): string
    {
        $message = (string) $this->getProfile($profile)['reject']['message'];

        return $this->translator ? $this->translator->trans($message) : $message;
    }

    public function createException(string $profile, string $reason): AntiSpamException
    {
        return new AntiSpamException(
            $profile,
            $reason,
            (int) $this->getProfile($profile)['reject']['status_code'],
            $this->getRejectMessage($profile),
        );
    }

    private function checkHuman(array $config, string $profile, ?string $token, bool $honeypotFilled, ?Request $request): ?string
    {
        if ($honeypotFilled) {
            return 'honeypot';
        }

        if (!$token || !preg_match('/^(\d+)\.([a-f0-9]{64})$/', $token, $matches)) {
            return 'missing or malformed token';
        }

        if (!hash_equals($this->sign($matches[1]), $matches[2])) {
            return 'invalid token signature';
        }

        $elapsed = time() - (int) $matches[1];
        if ($elapsed < $config['min_delay']) {
            return 'too fast ('.$elapsed.'s)';
        }
        if ($config['max_age'] > 0 && $elapsed > $config['max_age']) {
            return 'token expired';
        }

        if ($config['rate_limit'] > 0) {
            $item = $this->cache->getItem('nyrodev_antispam_'.$profile.'_'.hash('sha256', (string) $request?->getClientIp()));
            $data = $item->isHit() ? $item->get() : null;
            if (!is_array($data) || ($data['start'] ?? 0) + $config['rate_window'] <= time()) {
                $data = ['start' => time(), 'count' => 0];
            }
            if ($data['count'] >= $config['rate_limit']) {
                return 'rate limit';
            }

            ++$data['count'];
            $item->set($data);
            $item->expiresAt(new DateTimeImmutable('@'.($data['start'] + $config['rate_window'])));
            $this->cache->save($item);
        }

        return null;
    }

    /**
     * Detect randomly generated content.
     * Each suspicious field adds one point; the request is rejected from the configured threshold.
     */
    private function checkGibberish(array $config, array $data): ?string
    {
        $rules = $config['gibberish'];
        if (!$rules['enabled']) {
            return null;
        }

        $data = array_map(
            static fn ($value) => trim((string) $value),
            array_filter($data, static fn ($value) => is_scalar($value) || $value instanceof Stringable),
        );
        $signals = [];

        foreach ($rules['no_digit'] as $field) {
            if (isset($data[$field]) && preg_match('/\d/', $data[$field])) {
                $signals[] = $field.' with digit';
            }
        }

        foreach ($rules['must_contain_space'] as $field => $minLength) {
            if (isset($data[$field]) && mb_strlen($data[$field]) >= $minLength && !preg_match('/\s/u', $data[$field])) {
                $signals[] = $field.' without space';
            }
        }

        foreach ($rules['regex'] as $field => $pattern) {
            if (isset($data[$field]) && '' !== $data[$field] && !preg_match($pattern, $data[$field])) {
                $signals[] = $field.' invalid';
            }
        }

        foreach ($rules['random_token'] as $field) {
            if (isset($data[$field]) && $this->isRandomToken($data[$field])) {
                $signals[] = $field.' random';
            }
        }

        if (count($signals) >= $rules['threshold']) {
            return 'gibberish: '.implode(', ', $signals);
        }

        return null;
    }

    /**
     * Random token: single word of 8+ chars mixing case in the middle of the word and/or digits.
     */
    private function isRandomToken(string $value): bool
    {
        if (mb_strlen($value) < 8 || preg_match('/[\s\-\'.]/u', $value)) {
            return false;
        }

        // Count lowercase -> uppercase transitions inside the word (ie: "TavRoLEVFF" = 2, "McDonald" = 1)
        $transitions = preg_match_all('/\p{Ll}\p{Lu}/u', $value);
        $hasDigit = (bool) preg_match('/\d/', $value);
        $hasLetter = (bool) preg_match('/\p{L}/u', $value);

        return $transitions >= 2 || ($hasDigit && $hasLetter && $transitions >= 1);
    }

    private function sign(string $value): string
    {
        return hash_hmac('sha256', 'antispam|'.$value, $this->secret);
    }
}
