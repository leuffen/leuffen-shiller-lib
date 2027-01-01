<?php

declare(strict_types=1);

use Leuffen\Shiller\Access\Exception\ConfigurationException;
use Leuffen\Shiller\Access\Exception\StorageException;
use Leuffen\Shiller\Access\Helper\Codec;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;

final class CodecTest extends TestCase
{
    public function testOpeningHoursAreQuotedForJekyll(): void
    {
        $hours = Codec::yaml(<<<'YAML'
        json:
          - dayOfWeek: 1
            from: 09:00
            till: 13:00
          - dayOfWeek: 1
            from: 14:30
            till: 17:00
        vacation:
          - from: 2027-01-02
            is_closed: true
        YAML, '_data/openhours.yml');

        self::assertSame('2027-01-02', $hours['vacation'][0]['from']);
        self::assertSame(1, $hours['json'][0]['dayOfWeek']);
        self::assertTrue($hours['vacation'][0]['is_closed']);

        // Ein PHP-Roundtrip allein würde fehlende Quotes für SafeYAML übersehen.
        $yaml = Codec::emitYaml($hours);
        foreach (['09:00', '13:00', '14:30', '17:00', '2027-01-02'] as $literal) {
            self::assertStringContainsString('"' . $literal . '"', $yaml);
        }
        self::assertSame($hours, Codec::yaml($yaml));
    }

    public function testFrontMatterPreservesTypesAndBody(): void
    {
        $header = [
            'title' => 'Kontakt: Öffnungszeiten',
            'phone' => '012345',
            'date' => '2027-01-01',
            'published' => false,
            'optional' => null,
            'order' => 3,
            'values' => ['on', 'yes', 'false', 'null', '', "Zeile 1\nZeile 2"],
        ];
        $body = "# Inhalt\n\n---\nText\n";
        $page = Codec::emitFrontMatter($header, $body);
        self::assertSame([$header, $body], Codec::frontMatter($page, 'kontakt.md'));
    }

    public function testParseFailureIncludesPathAndCause(): void
    {
        try {
            Codec::yaml("json: [\n", '_data/openhours.yml');
            self::fail('Malformed YAML accepted');
        } catch (ConfigurationException $error) {
            self::assertStringContainsString('_data/openhours.yml', $error->getMessage());
            self::assertInstanceOf(ParseException::class, $error->getPrevious());
        }
    }

    public function testUnsupportedValueRaisesStorageException(): void
    {
        try {
            Codec::emitYaml(['value' => new stdClass()]);
            self::fail('Unsupported object accepted');
        } catch (StorageException $error) {
            self::assertInstanceOf(DumpException::class, $error->getPrevious());
        }
    }
}
