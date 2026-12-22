<?php
require_once __DIR__ . '/../../includes/functions.php';
requireRole('ADMIN');

$fpdfPath = __DIR__ . '/../../fpdf/fpdf.php';
if (!is_file($fpdfPath)) {
    http_response_code(500);
    exit('PDF export is unavailable because the PDF library is missing.');
}
require_once $fpdfPath;

$db = Database::getInstance();
$stats = $db->fetch(
    "SELECT
        (SELECT COUNT(*) FROM users) AS total_users,
        (SELECT COUNT(*) FROM users WHERE role='ADOPTER') AS total_adopters,
        (SELECT COUNT(*) FROM users WHERE role IN ('SHELTER','VETERINARY')) AS total_shelters,
        (SELECT COUNT(*) FROM shelter_profiles WHERE is_verified=1) AS verified_shelters,
        (SELECT COUNT(*) FROM pets WHERE status!='Removed') AS total_pets,
        (SELECT COUNT(*) FROM pets WHERE status='Available') AS available_pets,
        (SELECT COUNT(*) FROM pets WHERE status='Pending') AS pending_pets,
        (SELECT COUNT(*) FROM pets WHERE status='Adopted') AS adopted_pets,
        (SELECT COUNT(*) FROM adoption_applications) AS total_applications,
        (SELECT COUNT(*) FROM adoption_applications WHERE status IN ('Validated','Approved')) AS validated_applications,
        (SELECT COUNT(*) FROM adoption_applications WHERE status='Rejected') AS rejected_applications,
        (SELECT COUNT(*) FROM messages) AS total_messages"
);

$registrationRange = (int) ($_GET['registration_range'] ?? 6);
if (!in_array($registrationRange, [6, 12, 24, 0], true)) {
    $registrationRange = 6;
}
$registrationSql = "SELECT DATE_FORMAT(created_at,'%b %Y') AS month,
                           DATE_FORMAT(created_at,'%Y-%m') AS month_key,
                           COUNT(*) AS count
                    FROM users";
$registrationParams = [];
if ($registrationRange > 0) {
    $start = (new DateTimeImmutable('first day of this month'))
        ->modify('-' . ($registrationRange - 1) . ' months');
    $registrationSql .= ' WHERE created_at >= ?';
    $registrationParams[] = $start->format('Y-m-d H:i:s');
}
$registrationSql .= ' GROUP BY month_key ORDER BY month_key';
$monthlyRegs = pa_fill_monthly_registration_chart(
    $db->fetchAll($registrationSql, $registrationParams),
    $registrationRange
);
$topSpecies = $db->fetchAll(
    "SELECT species, COUNT(*) AS count
       FROM pets
      WHERE status!='Removed'
      GROUP BY species
      ORDER BY count DESC"
);

function reportsPdfText(string $value): string {
    if (!function_exists('iconv')) {
        return $value;
    }
    $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
    return $converted === false ? $value : $converted;
}

class ReportsPDF extends FPDF {
    public function Header(): void {
        $this->SetFont('Arial', 'B', 16);
        $this->SetTextColor(15, 118, 110);
        $this->Cell(0, 10, 'PawAdopt - Reports and Analytics', 0, 1, 'L');
        $this->SetFont('Arial', '', 9);
        $this->SetTextColor(100, 116, 139);
        $this->Cell(0, 6, 'Generated: ' . date('Y-m-d H:i'), 0, 1, 'L');
        $this->Ln(4);
    }

    public function SectionTitle(string $title): void {
        $this->SetFont('Arial', 'B', 11);
        $this->SetTextColor(15, 23, 42);
        $this->Cell(0, 8, reportsPdfText($title), 0, 1, 'L');
        $this->SetDrawColor(13, 148, 136);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->Ln(2);
    }
}

$pdf = new ReportsPDF('P', 'mm', 'A4');
$pdf->SetTitle('PawAdopt Reports and Analytics');
$pdf->SetAuthor('PawAdopt');
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(true, 16);
$pdf->AddPage();

$pdf->SectionTitle('Overview');
$metricLabels = [
    'total_users' => 'Total users',
    'total_adopters' => 'Adopters',
    'total_shelters' => 'Shelters and veterinary accounts',
    'verified_shelters' => 'Verified shelters',
    'total_pets' => 'Total pets',
    'available_pets' => 'Available pets',
    'pending_pets' => 'Pending pets',
    'adopted_pets' => 'Adopted pets',
    'total_applications' => 'Applications',
    'validated_applications' => 'Validated applications',
    'rejected_applications' => 'Rejected applications',
    'total_messages' => 'Messages',
];
$pdf->SetFont('Arial', '', 9);
$pdf->SetTextColor(51, 65, 85);
foreach ($metricLabels as $key => $label) {
    $pdf->Cell(130, 7, reportsPdfText($label), 1, 0, 'L');
    $pdf->Cell(60, 7, number_format((int) ($stats[$key] ?? 0)), 1, 1, 'R');
}

$pdf->Ln(5);
$pdf->SectionTitle('User Registrations by Month');
$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(130, 7, 'Month', 1, 0, 'L');
$pdf->Cell(60, 7, 'Registrations', 1, 1, 'R');
$pdf->SetFont('Arial', '', 9);
foreach ($monthlyRegs as $row) {
    $pdf->Cell(130, 7, reportsPdfText((string) $row['month']), 1, 0, 'L');
    $pdf->Cell(60, 7, number_format((int) $row['count']), 1, 1, 'R');
}

$pdf->Ln(5);
$pdf->SectionTitle('Pets by Species');
$pdf->SetFont('Arial', 'B', 9);
$pdf->Cell(130, 7, 'Species', 1, 0, 'L');
$pdf->Cell(60, 7, 'Count', 1, 1, 'R');
$pdf->SetFont('Arial', '', 9);
foreach ($topSpecies as $species) {
    $pdf->Cell(130, 7, reportsPdfText((string) $species['species']), 1, 0, 'L');
    $pdf->Cell(60, 7, number_format((int) $species['count']), 1, 1, 'R');
}

$pdf->Output('D', 'PawAdopt_Reports_' . date('Y-m-d_H-i') . '.pdf');
exit;
