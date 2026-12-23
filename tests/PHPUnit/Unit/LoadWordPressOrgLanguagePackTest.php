<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use Psr\Container\ContainerInterface;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class LoadWordPressOrgLanguagePackTest extends MonkeryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('WP_LANG_DIR')) {
            define('WP_LANG_DIR', '/tmp/wp-content/languages');
        }
    }

    /**
     * GIVEN a locale string is passed by the hook
     * WHEN the language pack loader runs
     * THEN the plugin text domain is loaded from the language pack of that locale
     * AND the site locale is not determined
     */
    public function testLoadsPackOfGivenLocale(): void
    {
        Functions\expect('determine_locale')->never();
        $loaded = $this->recordLoadTextdomain();

        $this->loader()('de_DE');

        self::assertSame(
            [['paypal-point-of-sale', WP_LANG_DIR . '/plugins/zettle-pos-integration-de_DE.mo', 'de_DE']],
            $loaded()
        );
    }

    /**
     * GIVEN the hook passes no usable locale
     * WHEN the language pack loader runs
     * THEN the locale is determined from WordPress
     * AND the language pack of that locale is loaded
     *
     * @dataProvider unusableLocaleProvider
     */
    public function testFallsBackToDeterminedLocale(mixed $input): void
    {
        Functions\expect('determine_locale')->once()->andReturn('fr_FR');
        $loaded = $this->recordLoadTextdomain();

        $this->loader()($input);

        self::assertSame(
            [['paypal-point-of-sale', WP_LANG_DIR . '/plugins/zettle-pos-integration-fr_FR.mo', 'fr_FR']],
            $loaded()
        );
    }

    public function unusableLocaleProvider(): array
    {
        return [
            'empty string from init' => [''],
            'null' => [null],
            'array' => [['de_DE']],
            'integer' => [42],
        ];
    }

    /**
     * GIVEN the hook passes no argument
     * WHEN the language pack loader runs
     * THEN the locale is determined from WordPress
     */
    public function testWithoutArgumentUsesDeterminedLocale(): void
    {
        Functions\expect('determine_locale')->once()->andReturn('es_ES');
        $loaded = $this->recordLoadTextdomain();

        $this->loader()();

        self::assertSame('es_ES', $loaded()[0][2]);
    }

    private function recordLoadTextdomain(): callable
    {
        $calls = [];
        Functions\when('load_textdomain')->alias(
            static function ($domain, $path, $locale) use (&$calls): bool {
                $calls[] = [$domain, $path, $locale];

                return true;
            }
        );

        return static function () use (&$calls): array {
            return $calls;
        };
    }

    private function loader(): callable
    {
        $services = require dirname(__DIR__, 3) . '/src/services.php';

        return $services['paypal-pos.load-wordpress-org-language-pack'](Mockery::mock(ContainerInterface::class));
    }
}
