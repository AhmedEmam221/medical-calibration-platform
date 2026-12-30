<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\EquipmentCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\CalibrationReportService;
use App\Services\CalibrationRequestService;
use App\Support\CalibrationStatus;
use App\Support\EquipmentStatus;
use App\Support\ReportResults;
use App\Support\ReportStatus;
use App\Support\RequestPriority;
use App\Support\ReviewDecision;
use App\Support\Roles;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Fictional demo data for the Medical Device Calibration Management Platform.
 *
 * Every organization, person, e-mail address, phone number, device serial number and
 * certificate in this file is invented for demonstration purposes only.
 *
 * All workflow states are produced through the real application services so that the
 * seeded audit trail, notifications, report versions and certificates are consistent.
 *
 * Demo password for every seeded account: Password123!
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $today = Carbon::today();
        $password = 'Password123!';

        /** @var CalibrationRequestService $requestService */
        $requestService = app(CalibrationRequestService::class);
        /** @var CalibrationReportService $reportService */
        $reportService = app(CalibrationReportService::class);

        // ------------------------------------------------------------------
        // Organizations
        // ------------------------------------------------------------------
        $company = Organization::create([
            'name' => 'Apex Medical Calibration Services',
            'type' => Organization::TYPE_CALIBRATION_COMPANY,
            'code' => 'AMCS',
            'email' => 'ops@apexcalib.test',
            'phone' => '+20 2 2555 0100',
            'address' => '18 El-Salam Medical Park, Heliopolis',
            'city' => 'Cairo',
            'country' => 'Egypt',
            'contact_person' => 'Mona Adel',
            'is_active' => true,
        ]);

        $cmc = Organization::create([
            'name' => 'Cairo Medical Center',
            'type' => Organization::TYPE_CUSTOMER,
            'code' => 'CMC',
            'email' => 'admin@cairo-med.test',
            'phone' => '+20 2 2530 4400',
            'address' => '7 Corniche Medical District',
            'city' => 'Cairo',
            'country' => 'Egypt',
            'contact_person' => 'Dr. Hana Samir',
            'is_active' => true,
        ]);

        $adl = Organization::create([
            'name' => 'Alexandria Diagnostics Lab',
            'type' => Organization::TYPE_CUSTOMER,
            'code' => 'ADL',
            'email' => 'quality@alex-lab.test',
            'phone' => '+20 3 4290 7700',
            'address' => '14 Smouha Medical District',
            'city' => 'Alexandria',
            'country' => 'Egypt',
            'contact_person' => 'Dina Farouk',
            'is_active' => true,
        ]);

        // ------------------------------------------------------------------
        // Branches
        // ------------------------------------------------------------------
        $cmcMain = Branch::create([
            'organization_id' => $cmc->id,
            'name' => 'Main Hospital',
            'code' => 'CMC-MAIN',
            'address' => '7 Corniche Medical District',
            'city' => 'Cairo',
            'phone' => '+20 2 2530 4401',
            'contact_person' => 'Dr. Hana Samir',
            'is_active' => true,
        ]);

        $cmcNasr = Branch::create([
            'organization_id' => $cmc->id,
            'name' => 'Nasr City Clinic',
            'code' => 'CMC-NASR',
            'address' => '23 Abbas El-Akkad Street, Nasr City',
            'city' => 'Cairo',
            'phone' => '+20 2 2402 8800',
            'contact_person' => 'Dr. Sherif Kamal',
            'is_active' => true,
        ]);

        $adlMain = Branch::create([
            'organization_id' => $adl->id,
            'name' => 'Main Laboratory',
            'code' => 'ADL-MAIN',
            'address' => '14 Smouha Medical District',
            'city' => 'Alexandria',
            'phone' => '+20 3 4290 7701',
            'contact_person' => 'Dina Farouk',
            'is_active' => true,
        ]);

        $adlBorg = Branch::create([
            'organization_id' => $adl->id,
            'name' => 'Borg El Arab Collection Point',
            'code' => 'ADL-BORG',
            'address' => '5 Cairo-Alexandria Desert Road, Borg El Arab',
            'city' => 'Alexandria',
            'phone' => '+20 3 4600 1200',
            'contact_person' => 'Dina Farouk',
            'is_active' => true,
        ]);

        // ------------------------------------------------------------------
        // Users (all fictional)
        // ------------------------------------------------------------------
        $admin = User::create([
            'organization_id' => $company->id,
            'name' => 'Omar Hassan',
            'email' => 'admin@calibpro.test',
            'password' => $password,
            'role' => Roles::ADMIN,
            'phone' => '+20 100 000 0101',
            'job_title' => 'Platform Administrator',
            'is_active' => true,
        ]);

        $ops = User::create([
            'organization_id' => $company->id,
            'name' => 'Mona Adel',
            'email' => 'ops@calibpro.test',
            'password' => $password,
            'role' => Roles::CUSTOMER_SERVICE,
            'phone' => '+20 100 000 0102',
            'job_title' => 'Customer Service Coordinator',
            'is_active' => true,
        ]);

        $engineer1 = User::create([
            'organization_id' => $company->id,
            'name' => 'Karim Mostafa',
            'email' => 'engineer1@calibpro.test',
            'password' => $password,
            'role' => Roles::FIELD_ENGINEER,
            'phone' => '+20 100 000 0103',
            'job_title' => 'Senior Field Service Engineer',
            'is_active' => true,
        ]);

        $engineer2 = User::create([
            'organization_id' => $company->id,
            'name' => 'Youssef Tarek',
            'email' => 'engineer2@calibpro.test',
            'password' => $password,
            'role' => Roles::FIELD_ENGINEER,
            'phone' => '+20 100 000 0104',
            'job_title' => 'Field Service Engineer',
            'is_active' => true,
        ]);

        $reviewer = User::create([
            'organization_id' => $company->id,
            'name' => 'Dr. Salma Nabil',
            'email' => 'reviewer@calibpro.test',
            'password' => $password,
            'role' => Roles::TECHNICAL_REVIEWER,
            'phone' => '+20 100 000 0105',
            'job_title' => 'Technical Reviewer',
            'is_active' => true,
        ]);

        $approver = User::create([
            'organization_id' => $company->id,
            'name' => 'Tarek El-Sayed',
            'email' => 'approver@calibpro.test',
            'password' => $password,
            'role' => Roles::FINAL_APPROVER,
            'phone' => '+20 100 000 0106',
            'job_title' => 'Final Approver',
            'is_active' => true,
        ]);

        $cmcUser = User::create([
            'organization_id' => $cmc->id,
            'branch_id' => $cmcMain->id,
            'name' => 'Dr. Hana Samir',
            'email' => 'customer@cairo-med.test',
            'password' => $password,
            'role' => Roles::CUSTOMER,
            'phone' => '+20 100 000 0201',
            'job_title' => 'Biomedical Engineering Director',
            'is_active' => true,
        ]);

        $adlUser = User::create([
            'organization_id' => $adl->id,
            'branch_id' => $adlMain->id,
            'name' => 'Dina Farouk',
            'email' => 'customer2@alex-lab.test',
            'password' => $password,
            'role' => Roles::CUSTOMER,
            'phone' => '+20 100 000 0202',
            'job_title' => 'Laboratory Quality Manager',
            'is_active' => true,
        ]);

        $cmc->members()->attach($cmcUser->id, ['role' => 'customer_admin']);
        $adl->members()->attach($adlUser->id, ['role' => 'customer_admin']);

        // ------------------------------------------------------------------
        // Equipment categories
        // ------------------------------------------------------------------
        $categories = [];
        $categoryDefinitions = [
            'patient_monitors' => ['Patient Monitors', 'Bedside and transport vital-signs monitors.'],
            'infusion_pumps' => ['Infusion Pumps', 'Volumetric infusion pumps and syringe drivers.'],
            'ventilators' => ['Ventilators', 'ICU and transport mechanical ventilators.'],
            'defibrillators' => ['Defibrillators', 'Manual defibrillators, AED units and pacing systems.'],
            'ecg' => ['ECG & Cardiology', 'Electrocardiographs, Holter monitors and stress-test systems.'],
            'lab_analyzers' => ['Laboratory Analyzers', 'Clinical chemistry, hematology and immunoassay analyzers.'],
            'centrifuges' => ['Centrifuges', 'Benchtop and floor-standing laboratory centrifuges.'],
            'imaging' => ['Diagnostic Imaging', 'Ultrasound, X-ray and mobile imaging systems.'],
            'sterilizers' => ['Autoclaves & Sterilizers', 'Steam sterilizers used for surgical instruments.'],
        ];

        foreach ($categoryDefinitions as $key => [$name, $description]) {
            $categories[$key] = EquipmentCategory::create([
                'name' => $name,
                'description' => $description,
            ]);
        }

        // ------------------------------------------------------------------
        // Equipment (13 devices across both customer organizations)
        // ------------------------------------------------------------------
        $equipmentDefinitions = [
            'icu_monitor' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcMain->id, 'category_id' => $categories['patient_monitors']->id,
                'name' => 'ICU Bedside Monitor 01', 'manufacturer' => 'Philips', 'model' => 'IntelliVue MX450',
                'serial_number' => 'CMC-PM-0001', 'asset_tag' => 'CMC-AST-0001', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(350)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(12)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'ICU bed 1 shared monitor. Due for renewal soon.',
            ],
            'infusion_pump' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcMain->id, 'category_id' => $categories['infusion_pumps']->id,
                'name' => 'Infusion Pump IP-102', 'manufacturer' => 'B. Braun', 'model' => 'Infusomat Space',
                'serial_number' => 'CMC-IP-0102', 'asset_tag' => 'CMC-AST-0102', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(395)->toDateString(),
                'next_calibration_due_date' => $today->copy()->subDays(30)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Overdue annual calibration flagged during ICU rounds.',
            ],
            'ventilator' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcMain->id, 'category_id' => $categories['ventilators']->id,
                'name' => 'Ventilator V-200', 'manufacturer' => 'Dräger', 'model' => 'Savina 300',
                'serial_number' => 'CMC-VN-0200', 'asset_tag' => 'CMC-AST-0200', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(275)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(90)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::MAINTENANCE,
                'notes' => 'Preventive maintenance in progress; calibration visit scheduled.',
            ],
            'defibrillator' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcMain->id, 'category_id' => $categories['defibrillators']->id,
                'name' => 'Defibrillator D-05', 'manufacturer' => 'Zoll', 'model' => 'R Series Plus',
                'serial_number' => 'CMC-DF-0005', 'asset_tag' => 'CMC-AST-0005', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(425)->toDateString(),
                'next_calibration_due_date' => $today->copy()->subDays(60)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OUT_OF_SERVICE,
                'notes' => 'Out of service pending biomedical safety clearance. Certificate issuance does not change operational status automatically.',
            ],
            'ecg_cart' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcMain->id, 'category_id' => $categories['ecg']->id,
                'name' => '12-Lead ECG Cart ECG-04', 'manufacturer' => 'GE Healthcare', 'model' => 'MAC 2000',
                'serial_number' => 'CMC-ECG-0004', 'asset_tag' => 'CMC-AST-0004', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(430)->toDateString(),
                'next_calibration_due_date' => $today->copy()->subDays(65)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Outpatient cardiology clinic.',
            ],
            'syringe_pump' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcNasr->id, 'category_id' => $categories['infusion_pumps']->id,
                'name' => 'Syringe Pump SP-118', 'manufacturer' => 'Fresenius Kabi', 'model' => 'Injectomat Agilia',
                'serial_number' => 'CMC-SP-0118', 'asset_tag' => 'CMC-AST-0118', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(300)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(65)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Outpatient treatment room.',
            ],
            'nasr_monitor' => [
                'organization_id' => $cmc->id, 'branch_id' => $cmcNasr->id, 'category_id' => $categories['patient_monitors']->id,
                'name' => 'Patient Monitor 02 (Nasr)', 'manufacturer' => 'GE Healthcare', 'model' => 'CARESCAPE B450',
                'serial_number' => 'CMC-PM-0002', 'asset_tag' => 'CMC-AST-0002', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(185)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(180)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => null,
            ],
            'chemistry_analyzer' => [
                'organization_id' => $adl->id, 'branch_id' => $adlMain->id, 'category_id' => $categories['lab_analyzers']->id,
                'name' => 'Chemistry Analyzer CA-500', 'manufacturer' => 'Roche', 'model' => 'cobas c 501',
                'serial_number' => 'ADL-CA-0500', 'asset_tag' => 'ADL-AST-0500', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(340)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(25)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Clinical chemistry bench.',
            ],
            'hematology_analyzer' => [
                'organization_id' => $adl->id, 'branch_id' => $adlMain->id, 'category_id' => $categories['lab_analyzers']->id,
                'name' => 'Hematology Analyzer HA-300', 'manufacturer' => 'Sysmex', 'model' => 'XN-550',
                'serial_number' => 'ADL-HA-0300', 'asset_tag' => 'ADL-AST-0300', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(245)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(120)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Hematology bench A.',
            ],
            'centrifuge' => [
                'organization_id' => $adl->id, 'branch_id' => $adlMain->id, 'category_id' => $categories['centrifuges']->id,
                'name' => 'Benchtop Centrifuge C-12', 'manufacturer' => 'Eppendorf', 'model' => '5810 R',
                'serial_number' => 'ADL-CF-0012', 'asset_tag' => 'ADL-AST-0012', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(395)->toDateString(),
                'next_calibration_due_date' => $today->copy()->subDays(30)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Sample preparation room. Report returned for correction.',
            ],
            'sterilizer' => [
                'organization_id' => $adl->id, 'branch_id' => $adlMain->id, 'category_id' => $categories['sterilizers']->id,
                'name' => 'Steam Sterilizer ST-40', 'manufacturer' => 'Tuttnauer', 'model' => '5075 ELC',
                'serial_number' => 'ADL-ST-0040', 'asset_tag' => 'ADL-AST-0040', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(215)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(150)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::MAINTENANCE,
                'notes' => 'Gasket replaced; awaiting final approval of the calibration report.',
            ],
            'ultrasound' => [
                'organization_id' => $adl->id, 'branch_id' => $adlBorg->id, 'category_id' => $categories['imaging']->id,
                'name' => 'Ultrasound System US-7', 'manufacturer' => 'Siemens Healthineers', 'model' => 'Acuson Sequoia',
                'serial_number' => 'ADL-US-0007', 'asset_tag' => 'ADL-AST-0007', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(360)->toDateString(),
                'next_calibration_due_date' => $today->copy()->addDays(5)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::OPERATIONAL,
                'notes' => 'Satellite collection point ultrasound room.',
            ],
            'mobile_xray' => [
                'organization_id' => $adl->id, 'branch_id' => $adlMain->id, 'category_id' => $categories['imaging']->id,
                'name' => 'Mobile X-Ray Unit XR-2', 'manufacturer' => 'GE Healthcare', 'model' => 'Optima XR240amx',
                'serial_number' => 'ADL-XR-0002', 'asset_tag' => 'ADL-AST-0002', 'calibration_interval_months' => 12,
                'last_calibration_date' => $today->copy()->subDays(730)->toDateString(),
                'next_calibration_due_date' => $today->copy()->subDays(365)->toDateString(),
                'equipment_operational_status' => EquipmentStatus::RETIRED,
                'notes' => 'Decommissioned; replaced by the digital radiography room. Retired equipment cannot be added to new requests.',
            ],
        ];

        /** @var array<string, Equipment> $equipment */
        $equipment = [];
        foreach ($equipmentDefinitions as $key => $attributes) {
            $equipment[$key] = Equipment::create($attributes);
        }

        // ------------------------------------------------------------------
        // Seeding helpers
        // ------------------------------------------------------------------
        $createRequest = function (User $actor, Branch $branch, array $items, string $priority, string $description) use ($requestService): \App\Models\CalibrationRequest {
            return $requestService->create($actor, [
                'organization_id' => $branch->organization_id,
                'branch_id' => $branch->id,
                'description' => $description,
                'priority' => $priority,
                'equipment_ids' => array_map(fn (Equipment $item) => $item->id, $items),
            ]);
        };

        $measurement = function (string $parameter, ?string $unit, ?float $reference, float $measured, ?float $tolMin, ?float $tolMax, ?string $remarks = null): array {
            return [
                'parameter_name' => $parameter,
                'unit' => $unit,
                'reference_value' => $reference,
                'measured_value' => $measured,
                'tolerance_min' => $tolMin,
                'tolerance_max' => $tolMax,
                'remarks' => $remarks,
            ];
        };

        $defaultStandards = [
            [
                'name' => 'Fluke Biomedical ESA620 Electrical Safety Analyzer',
                'certificate_number' => 'STD-ESA620-2026-014',
                'valid_until' => $today->copy()->addMonths(8)->toDateString(),
            ],
        ];

        $reportContent = function (string $calibrationDate, string $nextDueDate, string $result, string $summary, array $measurements, ?array $standards = null) use ($defaultStandards): array {
            return [
                'calibration_date' => $calibrationDate,
                'next_due_date' => $nextDueDate,
                'overall_result' => $result,
                'summary' => $summary,
                'environmental_conditions' => [
                    'temperature_c' => 22.5,
                    'humidity_percent' => 45,
                ],
                'standards_used' => $standards ?? $defaultStandards,
                'measurements' => $measurements,
            ];
        };

        $dueIn12Months = fn (Carbon $calibrationDate): string => $calibrationDate->copy()->addMonths(12)->toDateString();

        // ------------------------------------------------------------------
        // 1) NEW — CMC annual calibration of the ICU bedside monitor
        // ------------------------------------------------------------------
        $createRequest(
            $cmcUser,
            $cmcMain,
            [$equipment['icu_monitor']],
            RequestPriority::HIGH,
            'Annual preventive calibration for the ICU bedside monitor ahead of the winter census.'
        );

        // ------------------------------------------------------------------
        // 2) UNDER_REVIEW — CMC Nasr City syringe pump
        // ------------------------------------------------------------------
        $reqReview = $createRequest(
            $cmcUser,
            $cmcNasr,
            [$equipment['syringe_pump']],
            RequestPriority::NORMAL,
            'Six-month calibration check for the outpatient treatment room syringe pump.'
        );
        $requestService->acknowledge($reqReview, $ops);

        // ------------------------------------------------------------------
        // 3) CANCELLED by the customer — ADL ultrasound at Borg El Arab
        // ------------------------------------------------------------------
        $reqCancelled = $createRequest(
            $adlUser,
            $adlBorg,
            [$equipment['ultrasound']],
            RequestPriority::LOW,
            'Annual calibration of the satellite collection point ultrasound system.'
        );
        $requestService->acknowledge($reqCancelled, $ops);
        $requestService->cancel(
            $reqCancelled,
            $adlUser,
            'Calibration visit postponed to next quarter; the unit will be resubmitted when the examination room is available.'
        );

        // ------------------------------------------------------------------
        // 4) SCHEDULED (no engineer yet) — ADL chemistry analyzer
        // ------------------------------------------------------------------
        $reqUnassigned = $createRequest(
            $adlUser,
            $adlMain,
            [$equipment['chemistry_analyzer']],
            RequestPriority::HIGH,
            'Calibration of the chemistry analyzer ahead of the accreditation audit.'
        );
        $requestService->acknowledge($reqUnassigned, $ops);
        $requestService->schedule($reqUnassigned, $ops, [
            'scheduled_date' => $today->copy()->addDays(7)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '11:00',
            'location' => 'Clinical Chemistry Lab, Ground Floor',
            'notes' => 'Visitor badge required from reception.',
        ]);

        // ------------------------------------------------------------------
        // 5) SCHEDULED (engineer1 assigned) — CMC ventilator
        // ------------------------------------------------------------------
        $reqScheduled = $createRequest(
            $cmcUser,
            $cmcMain,
            [$equipment['ventilator']],
            RequestPriority::NORMAL,
            'Preventive calibration of the ICU ventilator after maintenance completion.'
        );
        $requestService->acknowledge($reqScheduled, $ops);
        $requestService->schedule($reqScheduled, $ops, [
            'scheduled_date' => $today->copy()->addDays(3)->toDateString(),
            'start_time' => '10:00',
            'end_time' => '12:00',
            'location' => 'ICU, Bed 4',
            'notes' => 'Coordinate with the ICU charge nurse.',
        ]);
        $requestService->assignEngineer($reqScheduled, $ops, $engineer1->id, 'Primary engineer for ICU ventilators.');

        // ------------------------------------------------------------------
        // 6) IN_PROGRESS — ADL hematology analyzer, with a DRAFT report
        // ------------------------------------------------------------------
        $reqInProgress = $createRequest(
            $ops,
            $adlMain,
            [$equipment['hematology_analyzer']],
            RequestPriority::NORMAL,
            'Routine calibration requested on behalf of the laboratory quality manager.'
        );
        $requestService->acknowledge($reqInProgress, $ops);
        $requestService->schedule($reqInProgress, $ops, [
            'scheduled_date' => $today->toDateString(),
            'start_time' => '08:30',
            'end_time' => '10:00',
            'location' => 'Hematology Bench A',
        ]);
        $requestService->assignEngineer($reqInProgress, $ops, $engineer1->id);
        $requestService->startWork($reqInProgress, $engineer1);
        $reportService->createReport($reqInProgress->fresh(), $engineer1, array_merge(
            ['equipment_id' => $equipment['hematology_analyzer']->id],
            $reportContent(
                $today->toDateString(),
                $dueIn12Months($today),
                ReportResults::PASS,
                'Draft in progress: control materials and linearity checks completed on bench A. Pending final review of the platelet channel before submission.',
                [
                    $measurement('Leukocyte count (control)', '10^9/L', 6.5, 6.42, 5.5, 7.5),
                    $measurement('Erythrocyte count (control)', '10^12/L', 4.8, 4.78, 4.4, 5.2),
                    $measurement('Hemoglobin (control)', 'g/dL', 14.2, 14.1, 13.5, 14.8),
                    $measurement('Platelet count (control)', '10^9/L', 250.0, 246.0, 220.0, 280.0),
                ]
            )
        ));

        // ------------------------------------------------------------------
        // 7) REPORT_SUBMITTED — CMC infusion pump (engineer2)
        // ------------------------------------------------------------------
        $reqSubmitted = $createRequest(
            $cmcUser,
            $cmcMain,
            [$equipment['infusion_pump']],
            RequestPriority::URGENT,
            'Overdue calibration for the ICU infusion pump; device flagged during morning rounds.'
        );
        $requestService->acknowledge($reqSubmitted, $ops);
        $requestService->schedule($reqSubmitted, $ops, [
            'scheduled_date' => $today->copy()->subDays(2)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'location' => 'ICU Equipment Room',
        ]);
        $requestService->assignEngineer($reqSubmitted, $ops, $engineer2->id);
        $requestService->startWork($reqSubmitted, $engineer2);
        $submittedDate = $today->copy()->subDays(2);
        $reportSubmitted = $reportService->createReport($reqSubmitted->fresh(), $engineer2, array_merge(
            ['equipment_id' => $equipment['infusion_pump']->id],
            $reportContent(
                $submittedDate->toDateString(),
                $dueIn12Months($submittedDate),
                ReportResults::PASS,
                'Flow rate, occlusion alarm pressure and delivered volume verified against the manufacturer specification. Unit released back to the ward after calibration.',
                [
                    $measurement('Flow rate accuracy (25 mL/h)', 'mL/h', 25.0, 24.6, 24.0, 26.0),
                    $measurement('Occlusion alarm pressure', 'kPa', 120.0, 118.5, 108.0, 132.0),
                    $measurement('Delivered volume (1 hour)', 'mL', 100.0, 99.2, 95.0, 105.0),
                ]
            )
        ));
        $reportService->submit($reportSubmitted, $engineer2, 'seed-infusion-pump-v1');

        // ------------------------------------------------------------------
        // 8) TECHNICAL_REVIEW — CMC Nasr patient monitor (engineer2, claimed by reviewer)
        // ------------------------------------------------------------------
        $reqTechReview = $createRequest(
            $cmcUser,
            $cmcNasr,
            [$equipment['nasr_monitor']],
            RequestPriority::NORMAL,
            'Annual calibration of the Nasr City Clinic patient monitor.'
        );
        $requestService->acknowledge($reqTechReview, $ops);
        $requestService->schedule($reqTechReview, $ops, [
            'scheduled_date' => $today->copy()->subDays(3)->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:30',
            'location' => 'Outpatient monitoring room',
        ]);
        $requestService->assignEngineer($reqTechReview, $ops, $engineer2->id);
        $requestService->startWork($reqTechReview, $engineer2);
        $techReviewDate = $today->copy()->subDays(3);
        $reportTechReview = $reportService->createReport($reqTechReview->fresh(), $engineer2, array_merge(
            ['equipment_id' => $equipment['nasr_monitor']->id],
            $reportContent(
                $techReviewDate->toDateString(),
                $dueIn12Months($techReviewDate),
                ReportResults::PASS,
                'ECG amplitude, pulse oximetry accuracy and non-invasive blood pressure were verified with a patient simulator across the clinical range.',
                [
                    $measurement('ECG amplitude (1 mV calibration)', 'mV', 1.0, 0.99, 0.95, 1.05),
                    $measurement('SpO2 accuracy (98%)', '%', 98.0, 97.5, 96.0, 100.0),
                    $measurement('NIBP pressure (120 mmHg)', 'mmHg', 120.0, 121.0, 115.0, 125.0),
                ]
            )
        ));
        $reportService->submit($reportTechReview, $engineer2, 'seed-nasr-monitor-v1');
        $reportService->startReview($reportTechReview->fresh(), $reviewer);

        // ------------------------------------------------------------------
        // 9) TECHNICALLY_APPROVED — ADL steam sterilizer (awaiting final approval)
        // ------------------------------------------------------------------
        $reqTechApproved = $createRequest(
            $ops,
            $adlMain,
            [$equipment['sterilizer']],
            RequestPriority::NORMAL,
            'Calibration of the steam sterilizer following chamber door gasket replacement.'
        );
        $requestService->acknowledge($reqTechApproved, $ops);
        $requestService->schedule($reqTechApproved, $ops, [
            'scheduled_date' => $today->copy()->subDays(4)->toDateString(),
            'start_time' => '13:00',
            'end_time' => '14:30',
            'location' => 'Central Sterile Services Department',
        ]);
        $requestService->assignEngineer($reqTechApproved, $ops, $engineer2->id);
        $requestService->startWork($reqTechApproved, $engineer2);
        $sterilizerDate = $today->copy()->subDays(4);
        $reportTechApproved = $reportService->createReport($reqTechApproved->fresh(), $engineer2, array_merge(
            ['equipment_id' => $equipment['sterilizer']->id],
            $reportContent(
                $sterilizerDate->toDateString(),
                $dueIn12Months($sterilizerDate),
                ReportResults::PASS,
                'Chamber temperature distribution, cycle holding time and pressure were verified after the gasket replacement. No steam leaks detected.',
                [
                    $measurement('Sterilization temperature', '°C', 134.0, 134.3, 133.0, 135.5),
                    $measurement('Cycle holding time', 'min', 4.0, 4.1, 3.8, 4.5),
                    $measurement('Chamber pressure', 'bar', 2.1, 2.12, 2.0, 2.2),
                ]
            )
        ));
        $reportService->submit($reportTechApproved, $engineer2, 'seed-sterilizer-v1');
        $reportService->startReview($reportTechApproved->fresh(), $reviewer);
        $reportService->reviewTechnical(
            $reportTechApproved->fresh(),
            $reviewer,
            ReviewDecision::ACTION_APPROVE,
            'Temperature and pressure traces are within tolerance; holding time verified with an independent data logger.'
        );

        // ------------------------------------------------------------------
        // 10) CERTIFICATE_ISSUED — CMC multi-item request (defibrillator + ECG cart)
        //     Both reports go through the full workflow; two certificates are issued.
        //     The defibrillator stays OUT_OF_SERVICE: approval never changes it.
        // ------------------------------------------------------------------
        $reqCertified = $createRequest(
            $cmcUser,
            $cmcMain,
            [$equipment['defibrillator'], $equipment['ecg_cart']],
            RequestPriority::HIGH,
            'Combined annual calibration for the crash-cart defibrillator and the outpatient ECG cart.'
        );
        $requestService->acknowledge($reqCertified, $ops);
        $requestService->schedule($reqCertified, $ops, [
            'scheduled_date' => $today->copy()->subDays(5)->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'location' => 'Biomedical Engineering Workshop',
        ]);
        $requestService->assignEngineer($reqCertified, $ops, $engineer1->id);
        $requestService->startWork($reqCertified, $engineer1);
        $workshopDate = $today->copy()->subDays(5);

        $defibStandards = [
            [
                'name' => 'Fluke Biomedical Impulse 7000DP Defibrillator Analyzer',
                'certificate_number' => 'STD-IMP7000-2026-021',
                'valid_until' => $today->copy()->addMonths(7)->toDateString(),
            ],
            $defaultStandards[0],
        ];

        $reportDefib = $reportService->createReport($reqCertified->fresh(), $engineer1, array_merge(
            ['equipment_id' => $equipment['defibrillator']->id],
            $reportContent(
                $workshopDate->toDateString(),
                $dueIn12Months($workshopDate),
                ReportResults::PASS,
                'Energy delivery at 50 J and 200 J, synchronised cardioversion delay and leakage current verified. Defibrillator remains out of service until the hospital biomedical team documents safety clearance.',
                [
                    $measurement('Energy delivery (50 J setting)', 'J', 50.0, 49.2, 47.5, 52.5),
                    $measurement('Energy delivery (200 J setting)', 'J', 200.0, 197.5, 190.0, 210.0),
                    $measurement('Synchronised cardioversion delay', 'ms', 10.0, 11.5, 0.0, 20.0),
                    $measurement('Patient leakage current', 'µA', 10.0, 6.8, 0.0, 50.0),
                ],
                $defibStandards
            )
        ));
        $reportService->submit($reportDefib, $engineer1, 'seed-defibrillator-v1');
        $reportService->startReview($reportDefib->fresh(), $reviewer);
        $reportService->reviewTechnical(
            $reportDefib->fresh(),
            $reviewer,
            ReviewDecision::ACTION_APPROVE,
            'Energy output and synchronised delay are within tolerance. Leakage current acceptable.'
        );
        $reportService->finalApproval(
            $reportDefib->fresh(),
            $approver,
            ReviewDecision::ACTION_APPROVE,
            'Approved for certificate release. Operational status remains out of service pending hospital safety clearance.'
        );

        $reportEcg = $reportService->createReport($reqCertified->fresh(), $engineer1, array_merge(
            ['equipment_id' => $equipment['ecg_cart']->id],
            $reportContent(
                $workshopDate->toDateString(),
                $dueIn12Months($workshopDate),
                ReportResults::PASS,
                'Amplitude accuracy, heart-rate accuracy and common-mode rejection verified with an ECG simulator. All leads and the patient cable passed inspection.',
                [
                    $measurement('Amplitude accuracy (1 mV)', 'mV', 1.0, 1.01, 0.95, 1.05),
                    $measurement('Heart rate accuracy (60 bpm)', 'bpm', 60.0, 60.4, 57.0, 63.0),
                    $measurement('Common-mode rejection ratio', 'dB', 90.0, 92.0, 85.0, 100.0),
                ]
            )
        ));
        $reportService->submit($reportEcg, $engineer1, 'seed-ecg-cart-v1');
        $reportService->startReview($reportEcg->fresh(), $reviewer);
        $reportService->reviewTechnical(
            $reportEcg->fresh(),
            $reviewer,
            ReviewDecision::ACTION_APPROVE,
            'Waveform amplitudes, rate accuracy and common-mode rejection meet the acceptance criteria.'
        );
        $reportService->finalApproval(
            $reportEcg->fresh(),
            $approver,
            ReviewDecision::ACTION_APPROVE,
            'Approved for release.'
        );

        // ------------------------------------------------------------------
        // 11) RETURNED_FOR_CORRECTION — ADL centrifuge (engineer1, returned by reviewer)
        // ------------------------------------------------------------------
        $reqReturned = $createRequest(
            $adlUser,
            $adlMain,
            [$equipment['centrifuge']],
            RequestPriority::HIGH,
            'Overdue calibration of the benchtop centrifuge used for sample preparation.'
        );
        $requestService->acknowledge($reqReturned, $ops);
        $requestService->schedule($reqReturned, $ops, [
            'scheduled_date' => $today->copy()->subDays(1)->toDateString(),
            'start_time' => '14:00',
            'end_time' => '15:00',
            'location' => 'Sample Preparation Room',
        ]);
        $requestService->assignEngineer($reqReturned, $ops, $engineer1->id);
        $requestService->startWork($reqReturned, $engineer1);
        $centrifugeDate = $today->copy()->subDays(1);
        $reportReturned = $reportService->createReport($reqReturned->fresh(), $engineer1, array_merge(
            ['equipment_id' => $equipment['centrifuge']->id],
            $reportContent(
                $centrifugeDate->toDateString(),
                $dueIn12Months($centrifugeDate),
                ReportResults::FAIL,
                'Low-speed and timer checks passed. The high-speed check recorded 12,400 rpm against a 14,000 rpm set point; the deviation is reported for technical review.',
                [
                    $measurement('Speed accuracy (1,000 rpm setting)', 'rpm', 1000.0, 985.0, 950.0, 1050.0),
                    $measurement('Speed accuracy (14,000 rpm setting)', 'rpm', 14000.0, 12400.0, 13500.0, 14500.0, 'Reading below the acceptable range.'),
                    $measurement('Timer accuracy (10 min)', 's', 600.0, 601.0, 590.0, 610.0),
                ]
            )
        ));
        $reportService->submit($reportReturned, $engineer1, 'seed-centrifuge-v1');
        $reportService->startReview($reportReturned->fresh(), $reviewer);
        $reportService->reviewTechnical(
            $reportReturned->fresh(),
            $reviewer,
            ReviewDecision::ACTION_RETURN,
            'The high-speed reading (12,400 rpm) is below the 13,500 rpm minimum. Inspect the rotor and tachometer, repeat the measurement and resubmit a corrected report.'
        );

        // ------------------------------------------------------------------
        // Summary for the console
        // ------------------------------------------------------------------
        if ($this->command) {
            $this->command->info('Seeded demo data:');
            $this->command->line('  Organizations: '.Organization::count().' (1 calibration company, 2 customers)');
            $this->command->line('  Branches: '.Branch::count().' | Users: '.User::count().' | Equipment: '.Equipment::count());
            $this->command->line('  Calibration requests: '.\App\Models\CalibrationRequest::count());
            $this->command->line('  Reports: '.\App\Models\CalibrationReport::count().' | Certificates: '.\App\Models\CertificateRecord::count());
            $this->command->line('  Report statuses: '.implode(', ', \App\Models\CalibrationReport::query()->select('status')->distinct()->pluck('status')->all()));
            $this->command->line('  Request statuses: '.implode(', ', \App\Models\CalibrationRequest::query()->select('status')->distinct()->pluck('status')->all()));
            $this->command->line('  Demo password for every account: '.$password);
        }
    }
}
