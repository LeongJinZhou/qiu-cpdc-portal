<?php

declare(strict_types=1);

namespace Cpdc\Tests\Unit;

use Cpdc\Http\ApiError;
use Cpdc\Supervision\Internships;
use Cpdc\Supervision\Signature;
use Cpdc\Supervision\SupervisionReport;
use Cpdc\Supervision\SupervisionSettings;
use Cpdc\Tests\FakePng;
use PHPUnit\Framework\TestCase;

/** Signature checks, visit states, day arithmetic and the address line of the report duty form. */
final class SupervisionLogicTest extends TestCase
{
    public function testASignatureIsAPngOfSensibleSize(): void
    {
        $this->assertSame(FakePng::bytes(), Signature::fromDataUrl(FakePng::dataUrl()));
        $this->assertSame(FakePng::dataUrl(), Signature::toDataUrl(FakePng::bytes()));
    }

    /** @return array<string, array{string}> */
    public static function badSignatures(): array
    {
        $gif = 'GIF89a' . str_repeat("\0", 20);

        return [
            'not a data URL' => ['https://example.test/sign.png'],
            'jpeg prefix' => ['data:image/jpeg;base64,' . base64_encode(FakePng::bytes())],
            'not base64' => ['data:image/png;base64,***'],
            'gif bytes with a png prefix' => ['data:image/png;base64,' . base64_encode($gif)],
            'too small' => [FakePng::dataUrl(50, 20)],
            'too wide' => [FakePng::dataUrl(5000, 200)],
            'too big' => ['data:image/png;base64,' . base64_encode(FakePng::bytes() . str_repeat('x', 200_001))],
            'empty' => ['data:image/png;base64,'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSignatures')]
    public function testOtherSignaturesAreRefused(string $dataUrl): void
    {
        try {
            Signature::fromDataUrl($dataUrl);
            $this->fail('accepted');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->status);
        }
    }

    public function testTheVisitStateFollowsTheDueDay(): void
    {
        $this->assertSame('later', SupervisionReport::visitState(null, '2027-01-18', '2027-01-14', 3));
        $this->assertSame('due', SupervisionReport::visitState(null, '2027-01-18', '2027-01-15', 3));
        $this->assertSame('due', SupervisionReport::visitState(null, '2027-01-18', '2027-01-18', 3));
        $this->assertSame('overdue', SupervisionReport::visitState(null, '2027-01-18', '2027-01-19', 3));
        $this->assertSame('done', SupervisionReport::visitState('2027-01-20 02:00:00', '2027-01-18', '2027-01-30', 3));
        $this->assertSame('due', SupervisionReport::visitState(null, '2027-01-18', '2027-01-18', 0));
    }

    public function testDaysAreAddedAcrossMonthsAndYears(): void
    {
        $this->assertSame('2027-01-18', Internships::addDays('2027-01-04', 14));
        $this->assertSame('2026-12-28', Internships::addDays('2027-01-04', -7));
        $this->assertSame('2028-03-01', Internships::addDays('2028-02-28', 2), 'leap year');
        $this->assertSame('2027-01-04', Internships::addDays('2027-01-04', 0));
    }

    public function testTheAddressSkipsEmptyParts(): void
    {
        $this->assertSame('1 Jalan Fake, Taman Contoh, 30000 Perak, Malaysia', Internships::address([
            'company_address_1' => '1 Jalan Fake', 'company_address_2' => 'Taman Contoh', 'company_address_3' => null,
            'company_postcode' => '30000', 'company_state' => 'Perak', 'company_country' => 'Malaysia',
        ]));
        $this->assertSame('Singapore', Internships::address(['company_country' => 'Singapore']));
        $this->assertSame('', Internships::address([]));
    }

    public function testEverySettingHasARangeThatHoldsItsDefault(): void
    {
        $defaults = ['report_duty_offset_days' => 0, 'report_duty_link_days' => 14, 'report_duty_resend_days' => 3,
            'report_duty_max_emails' => 3, 'visit_offset_days' => 14, 'visit_reminder_days_before' => 3];
        $this->assertSame(array_keys($defaults), array_keys(SupervisionSettings::RANGES));
        foreach (SupervisionSettings::RANGES as $key => [$min, $max]) {
            $this->assertGreaterThanOrEqual($min, $defaults[$key], $key);
            $this->assertLessThanOrEqual($max, $defaults[$key], $key);
        }
        $file = __DIR__ . '/../../../shared/schemas/supervision.settings.json';
        $schema = json_decode((string) file_get_contents($file), true);
        foreach (SupervisionSettings::RANGES as $key => [$min, $max]) {
            $property = $schema['properties'][$key];
            $this->assertSame([$min, $max], [$property['minimum'], $property['maximum']], $key);
        }
    }
}
