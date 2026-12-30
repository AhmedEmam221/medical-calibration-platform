<?php

namespace App\Services;

use App\Models\CalibrationReport;
use App\Models\CalibrationRequest;
use App\Models\CertificateRecord;
use App\Models\Organization;
use App\Models\User;
use App\Support\SimplePdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CertificateService
{
    public function __construct(private AuditService $audit)
    {
    }

    /**
     * Issues a certificate for a report that has just reached FINAL_APPROVED.
     * Must be called inside the final-approval database transaction.
     *
     * Side effects:
     *  - creates the certificate_records row (with a generated PDF),
     *  - updates equipment.last_calibration_date / next_calibration_due_date from the report,
     *  - intentionally does NOT change equipment.equipment_operational_status.
     */
    public function issue(CalibrationReport $report, User $issuer, CalibrationRequest $request): CertificateRecord
    {
        $report->loadMissing(['equipment', 'currentVersion.measurements', 'engineer']);
        $equipment = $report->equipment;
        $version = $report->currentVersion;

        $certificate = CertificateRecord::create([
            'certificate_number' => $this->nextCertificateNumber(),
            'calibration_report_id' => $report->id,
            'calibration_request_id' => $request->id,
            'equipment_id' => $equipment->id,
            'organization_id' => $request->organization_id,
            'issued_by_id' => $issuer->id,
            'issued_at' => now(),
            'status' => CertificateRecord::STATUS_ISSUED,
            'verification_code' => $this->generateVerificationCode(),
        ]);

        $oldDates = [
            'last_calibration_date' => $equipment->last_calibration_date ? $equipment->last_calibration_date->format('Y-m-d') : null,
            'next_calibration_due_date' => $equipment->next_calibration_due_date ? $equipment->next_calibration_due_date->format('Y-m-d') : null,
        ];

        // Only the calibration dates are updated from the approved report.
        // equipment_operational_status is left untouched on purpose: an approved calibration
        // never automatically returns a device to service.
        $equipment->last_calibration_date = $version->calibration_date;
        $equipment->next_calibration_due_date = $version->next_due_date;
        $equipment->save();

        $this->audit->log(
            'equipment.calibration_dates_updated',
            $equipment,
            $oldDates,
            [
                'last_calibration_date' => $version->calibration_date ? $version->calibration_date->format('Y-m-d') : null,
                'next_calibration_due_date' => $version->next_due_date ? $version->next_due_date->format('Y-m-d') : null,
                'certificate_id' => $certificate->id,
                'equipment_operational_status' => $equipment->equipment_operational_status,
            ],
            'Calibration dates updated after certificate issuance (operational status unchanged).',
            $issuer
        );

        try {
            $path = $this->generatePdf($certificate);
            $certificate->file_path = $path;
            $certificate->save();
        } catch (\Throwable $e) {
            // Never block certificate issuance on PDF rendering; the download endpoint
            // regenerates the document on demand.
            report($e);
        }

        return $certificate;
    }

    /**
     * Generates (or regenerates) the certificate PDF and stores it on the private disk.
     */
    public function generatePdf(CertificateRecord $certificate): string
    {
        $certificate->load([
            'organization',
            'equipment',
            'issuedBy',
            'request.branch',
            'report.engineer',
            'report.currentVersion.measurements',
            'report.technicallyApprovedBy',
            'report.finalApprovedBy',
        ]);

        $path = 'certificate-'.$certificate->certificate_number.'.pdf';
        Storage::disk('certificates')->put($path, $this->buildPdf($certificate));

        return $path;
    }

    private function nextCertificateNumber(): string
    {
        $prefix = 'CERT-'.now()->year.'-';
        $count = CertificateRecord::where('certificate_number', 'like', $prefix.'%')->lockForUpdate()->count();

        return $prefix.str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT);
    }

    private function generateVerificationCode(): string
    {
        do {
            $code = strtoupper(Str::random(4).'-'.Str::random(4).'-'.Str::random(4));
        } while (CertificateRecord::where('verification_code', $code)->exists());

        return $code;
    }

    private function buildPdf(CertificateRecord $certificate): string
    {
        $report = $certificate->report;
        $version = $report->currentVersion;
        $equipment = $certificate->equipment;
        $request = $certificate->request;

        $company = Organization::where('type', Organization::TYPE_CALIBRATION_COMPANY)->orderBy('id')->first();
        $companyName = $company ? $company->name : 'MedCalibrate';

        $pdf = new SimplePdf();
        $pdf->addPage();

        $width = $pdf->width();
        $height = $pdf->height();
        $left = 42.0;
        $right = $width - 42.0;
        $contentWidth = $right - $left;

        // ---------------------------------------------------------------- header
        $pdf->setFillColor(0.07, 0.20, 0.36);
        $pdf->rect(0, 0, $width, 94, true);
        $pdf->setFillColor(1, 1, 1);
        $pdf->textCentered($left, $contentWidth, 42, 'CERTIFICATE OF CALIBRATION', 20, true);
        $pdf->textCentered($left, $contentWidth, 62, $companyName, 11, true);
        $pdf->textCentered($left, $contentWidth, 77, 'Medical Device Calibration Management Portal', 8.5);

        $pdf->setFillColor(0.12, 0.12, 0.14);
        $pdf->setStrokeColor(0.72, 0.76, 0.81);

        $y = 124.0;
        $pdf->text($left, $y, 'Certificate No: '.$certificate->certificate_number, 12, true);
        $pdf->textRight($right, $y, 'Status: '.$certificate->status, 10, true);
        $y += 15;
        $pdf->text($left, $y, 'Verification Code: '.$certificate->verification_code, 9.5);
        $pdf->textRight($right, $y, 'Issued: '.$certificate->issued_at->format('Y-m-d H:i').' UTC', 9.5);
        $y += 9;
        $pdf->line($left, $y, $right, $y, 1.0);
        $y += 22;

        // ------------------------------------------------------ equipment / customer
        $colGap = 18.0;
        $colWidth = ($contentWidth - $colGap) / 2;
        $col2 = $left + $colWidth + $colGap;

        $field = function (float $x, float $top, string $label, ?string $value, float $labelWidth) use ($pdf, $colWidth): void {
            $pdf->text($x, $top, $label, 8.5, true);
            $maxChars = max(8, (int) floor(($colWidth - $labelWidth) / (9.5 * 0.5)));
            $text = ($value === null || $value === '') ? '-' : $value;
            if (mb_strlen($text) > $maxChars) {
                $text = mb_substr($text, 0, max(1, $maxChars - 3)).'...';
            }
            $pdf->text($x + $labelWidth, $top, $text, 9.5);
        };

        $pdf->text($left, $y, 'EQUIPMENT', 9.5, true);
        $pdf->text($col2, $y, 'CUSTOMER & CALIBRATION', 9.5, true);
        $y += 6;
        $pdf->line($left, $y, $left + $colWidth, $y, 0.5);
        $pdf->line($col2, $y, $right, $y, 0.5);
        $y += 15;

        $equipmentRows = [
            ['Equipment', $equipment->name],
            ['Manufacturer', $equipment->manufacturer],
            ['Model', $equipment->model],
            ['Serial Number', $equipment->serial_number],
            ['Asset Tag', $equipment->asset_tag],
            ['Operational Status', $equipment->equipment_operational_status],
        ];
        $customerRows = [
            ['Customer', $certificate->organization->name],
            ['Branch', $request->branch ? $request->branch->name : null],
            ['Calibration Date', $version->calibration_date ? $version->calibration_date->format('Y-m-d') : null],
            ['Next Due Date', $version->next_due_date ? $version->next_due_date->format('Y-m-d') : null],
            ['Overall Result', $version->overall_result],
            ['Engineer', $report->engineer ? $report->engineer->name : null],
        ];

        $rowCount = max(count($equipmentRows), count($customerRows));
        for ($i = 0; $i < $rowCount; $i++) {
            if (isset($equipmentRows[$i])) {
                $field($left, $y, $equipmentRows[$i][0], $equipmentRows[$i][1], 92.0);
            }
            if (isset($customerRows[$i])) {
                $field($col2, $y, $customerRows[$i][0], $customerRows[$i][1], 88.0);
            }
            $y += 14.5;
        }
        $y += 8;

        // ------------------------------------------------------------- results table
        $pdf->text($left, $y, 'CALIBRATION RESULTS', 9.5, true);
        $y += 6;
        $pdf->line($left, $y, $right, $y, 0.5);
        $y += 12;

        $columns = [
            ['#', 22.0, 'left'],
            ['Parameter', 162.0, 'left'],
            ['Reference', 62.0, 'right'],
            ['Measured', 62.0, 'right'],
            ['Deviation', 58.0, 'right'],
            ['Tolerance', 96.0, 'right'],
            ['Result', 49.0, 'right'],
        ];

        $drawTableHeader = function (float $top) use ($pdf, $left, $contentWidth, $columns): float {
            $pdf->setFillColor(0.92, 0.94, 0.97);
            $pdf->rect($left, $top, $contentWidth, 18, true);
            $pdf->setFillColor(0.12, 0.12, 0.14);
            $x = $left;
            foreach ($columns as [$label, $columnWidth, $align]) {
                if ($align === 'right') {
                    $pdf->textRight($x + $columnWidth - 6, $top + 12, $label, 8.5, true);
                } else {
                    $pdf->text($x + 6, $top + 12, $label, 8.5, true);
                }
                $x += $columnWidth;
            }

            return $top + 18;
        };

        $formatNumber = function ($value): string {
            if ($value === null) {
                return '-';
            }
            $formatted = rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');

            return $formatted === '-0' ? '0' : $formatted;
        };

        $y = $drawTableHeader($y);

        foreach ($version->measurements as $index => $measurement) {
            if ($y > $height - 100) {
                $pdf->addPage();
                $pdf->setFillColor(0.12, 0.12, 0.14);
                $pdf->text($left, 52, 'Certificate '.$certificate->certificate_number.' - calibration results (continued)', 9, true);
                $y = $drawTableHeader(62);
            }

            if ($index % 2 === 1) {
                $pdf->setFillColor(0.965, 0.972, 0.98);
                $pdf->rect($left, $y, $contentWidth, 16, true);
                $pdf->setFillColor(0.12, 0.12, 0.14);
            }

            $tolerance = '-';
            if ($measurement->tolerance_min !== null || $measurement->tolerance_max !== null) {
                $tolerance = ($measurement->tolerance_min !== null ? $formatNumber($measurement->tolerance_min) : '-inf')
                    .' .. '.($measurement->tolerance_max !== null ? $formatNumber($measurement->tolerance_max) : '+inf');
            }

            $result = $measurement->passed === null ? 'N/A' : ($measurement->passed ? 'PASS' : 'FAIL');

            $maxParameterChars = $measurement->unit ? 26 : 34;
            $parameter = $measurement->parameter_name;
            if (mb_strlen($parameter) > $maxParameterChars) {
                $parameter = mb_substr($parameter, 0, $maxParameterChars - 3).'...';
            }
            if ($measurement->unit) {
                $parameter .= ' ('.$measurement->unit.')';
            }

            $cells = [
                (string) ($index + 1),
                $parameter,
                $formatNumber($measurement->reference_value),
                $formatNumber($measurement->measured_value),
                $formatNumber($measurement->deviation),
                $tolerance,
                $result,
            ];

            $x = $left;
            foreach ($columns as $columnIndex => [$label, $columnWidth, $align]) {
                $bold = $columnIndex === 6;
                if ($align === 'right') {
                    $pdf->textRight($x + $columnWidth - 6, $y + 11, $cells[$columnIndex], 8.5, $bold);
                } else {
                    $pdf->text($x + 6, $y + 11, $cells[$columnIndex], 8.5, $bold);
                }
                $x += $columnWidth;
            }

            $y += 16;
        }

        $pdf->line($left, $y, $right, $y, 0.4);
        $y += 22;

        // ------------------------------------------------------------ standards used
        $standards = is_array($version->standards_used) ? $version->standards_used : [];
        if (! empty($standards)) {
            if ($y > $height - 120) {
                $pdf->addPage();
                $y = 60;
            }

            $pdf->setFillColor(0.12, 0.12, 0.14);
            $pdf->text($left, $y, 'STANDARDS & REFERENCE EQUIPMENT USED', 9.5, true);
            $y += 6;
            $pdf->line($left, $y, $right, $y, 0.5);
            $y += 14;

            foreach ($standards as $standard) {
                $line = '- '.($standard['name'] ?? 'Standard');
                if (! empty($standard['certificate_number'])) {
                    $line .= ' | Cert/ID: '.$standard['certificate_number'];
                }
                if (! empty($standard['valid_until'])) {
                    $line .= ' | Valid until: '.$standard['valid_until'];
                }

                foreach ($pdf->wrapLines($line, $contentWidth, 9, false) as $wrapped) {
                    if ($y > $height - 90) {
                        $pdf->addPage();
                        $y = 60;
                    }
                    $pdf->text($left, $y, $wrapped, 9);
                    $y += 13;
                }
            }
            $y += 10;
        }

        // ----------------------------------------------------------------- summary
        if (! empty($version->summary)) {
            if ($y > $height - 130) {
                $pdf->addPage();
                $y = 60;
            }

            $pdf->text($left, $y, 'SUMMARY / WORK PERFORMED', 9.5, true);
            $y += 6;
            $pdf->line($left, $y, $right, $y, 0.5);
            $y += 14;

            foreach ($pdf->wrapLines($version->summary, $contentWidth, 9.5, false) as $wrapped) {
                if ($y > $height - 100) {
                    $pdf->addPage();
                    $y = 60;
                }
                if ($wrapped !== '') {
                    $pdf->text($left, $y, $wrapped, 9.5);
                }
                $y += 14;
            }
            $y += 12;
        }

        // -------------------------------------------------------------- authorization
        if ($y > $height - 170) {
            $pdf->addPage();
            $y = 70;
        }

        $pdf->text($left, $y, 'AUTHORIZATION', 9.5, true);
        $y += 6;
        $pdf->line($left, $y, $right, $y, 0.5);
        $y += 20;

        $technical = $report->technicallyApprovedBy;
        $final = $report->finalApprovedBy;

        $pdf->text($left, $y, 'Technical Approval', 9, true);
        $pdf->text($col2, $y, 'Final Approval & Release', 9, true);
        $y += 15;
        $pdf->text($left, $y, 'Approved by: '.($technical ? $technical->name : '-'), 9.5);
        $pdf->text($col2, $y, 'Approved by: '.($final ? $final->name : '-'), 9.5);
        $y += 14;
        $pdf->text($left, $y, 'Date: '.($report->technically_approved_at ? $report->technically_approved_at->format('Y-m-d H:i').' UTC' : '-'), 9);
        $pdf->text($col2, $y, 'Date: '.($report->final_approved_at ? $report->final_approved_at->format('Y-m-d H:i').' UTC' : '-'), 9);
        $y += 30;
        $pdf->line($left, $y, $left + $colWidth - 10, $y, 0.5);
        $pdf->line($col2, $y, $right, $y, 0.5);
        $y += 11;
        $pdf->text($left, $y, 'Authorized electronic signature', 8);
        $pdf->text($col2, $y, 'Authorized electronic signature', 8);

        // ------------------------------------------------------------------ footers
        $pages = $pdf->pageCount();
        $pdf->setStrokeColor(0.78, 0.8, 0.84);
        $pdf->setFillColor(0.35, 0.35, 0.38);

        for ($page = 0; $page < $pages; $page++) {
            $pdf->line($left, $height - 46, $right, $height - 46, 0.4, $page);
            $pdf->text(
                $left,
                $height - 34,
                'Generated electronically. Verify authenticity with code '.$certificate->verification_code.'.',
                7.5,
                false,
                $page
            );
            $pdf->textRight($right, $height - 34, 'Page '.($page + 1).' of '.$pages, 7.5, false, $page);
        }

        return $pdf->output();
    }
}
