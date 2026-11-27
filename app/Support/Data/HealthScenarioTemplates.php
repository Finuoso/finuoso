<?php

namespace App\Support\Data;

use App\Enums\HealthService;

/**
 * Starting shapes for a what-if event: which kinds of care it usually brings
 * and roughly how many of each — **never a price**. What a delivery or a
 * night in hospital is billed at varies several times over by region and by
 * network, and an invented figure would be read as a fact about the reader's
 * own plan; the modal leaves every price blank and required.
 *
 * Three of these follow the coverage examples every Summary of Benefits and
 * Coverage carries (the SBC rule, 45 CFR 147.200) — having a baby, managing
 * type 2 diabetes, a simple fracture — using the kinds of care the federal
 * form lists for each, so a reader can set one beside their own SBC. The
 * counts are a starting point the reader is told to change.
 */
final class HealthScenarioTemplates
{
    /**
     * @return array<string, array{name: string, items: list<array{name: string, service: string, count: int}>}>
     */
    public static function all(): array
    {
        $item = fn (string $name, HealthService $service, int $count) => ['name' => $name, 'service' => $service->value, 'count' => $count];

        return [
            'fracture' => ['name' => 'A broken bone', 'items' => [
                $item('Emergency room', HealthService::EmergencyRoom, 1),
                $item('X-rays', HealthService::DiagnosticTest, 2),
                $item('Orthopedist visits', HealthService::Specialist, 3),
                $item('Physical therapy', HealthService::RehabTherapy, 8),
            ]],
            'baby' => ['name' => 'Having a baby', 'items' => [
                $item('Prenatal visits', HealthService::Specialist, 12),
                $item('Ultrasounds and blood work', HealthService::DiagnosticTest, 6),
                $item('Delivery (professional)', HealthService::Childbirth, 1),
                $item('Hospital stay', HealthService::InpatientStay, 1),
            ]],
            'chronic' => ['name' => 'Managing a chronic condition', 'items' => [
                $item('Primary care visits', HealthService::PrimaryCare, 4),
                $item('Lab tests', HealthService::DiagnosticTest, 4),
                $item('Monthly prescription', HealthService::RxTier2Retail, 12),
            ]],
            'surgery' => ['name' => 'A planned surgery', 'items' => [
                $item('Surgeon consults', HealthService::Specialist, 2),
                $item('Pre-op tests', HealthService::DiagnosticTest, 1),
                $item('Surgery', HealthService::OutpatientSurgery, 1),
                $item('Physical therapy', HealthService::RehabTherapy, 6),
            ]],
            'hospital' => ['name' => 'A hospital stay', 'items' => [
                $item('Emergency room', HealthService::EmergencyRoom, 1),
                $item('Hospital stay', HealthService::InpatientStay, 1),
                $item('Imaging', HealthService::Imaging, 1),
                $item('Follow-up visits', HealthService::Specialist, 2),
            ]],
            'specialty-drug' => ['name' => 'A new specialty drug', 'items' => [
                $item('Specialty prescription', HealthService::RxTier4Retail, 12),
            ]],
            'therapy' => ['name' => 'Weekly therapy', 'items' => [
                $item('Therapy sessions', HealthService::MentalOutpatient, 50),
            ]],
        ];
    }
}
