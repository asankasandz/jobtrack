<?php

// TEMPORARY DEMO DATA for the viva walkthrough - delete after use (see the
// cleanup note printed at the end). Not part of the application itself.
//
// Creates:
//  - 2 pending self-registrations (to demo the "approve + give Employee ID" flow)
//  - 6 approved applicants with real Employee IDs, logged-in-ready
//  - 3 extra open vacancies (on top of whatever already exists)
//  - several applications spread across different stages, each with a
//    realistic note in application_stage_history
//
// Safe to re-run: skips anything whose email/title already exists.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

require_once __DIR__ . '/../app/Core/Database.php';
require_once __DIR__ . '/../app/Models/User.php';
require_once __DIR__ . '/../app/Models/Vacancy.php';
require_once __DIR__ . '/../app/Models/Application.php';
require_once __DIR__ . '/../app/Models/ApplicationStageHistory.php';

$db = Database::connection();

// A minimal, genuinely valid one-page PDF (no library needed) so "Download CV"
// works during the demo instead of 404ing on a fake file.
function makeDemoPdf($lines)
{
    $content = "BT /F1 12 Tf 50 740 Td\n";
    foreach ($lines as $line) {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $content .= "($escaped) Tj 0 -18 Td\n";
    }
    $content .= "ET";
    $streamLen = strlen($content);

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        5 => "<< /Length $streamLen >>\nstream\n$content\nendstream",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "$num 0 obj\n$body\nendobj\n";
    }
    $xrefStart = strlen($pdf);
    $count = count($objects) + 1;
    $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xrefStart\n%%EOF";
    return $pdf;
}

function saveDemoResume($applicantName)
{
    $folder = __DIR__ . '/../storage/resumes';
    if (!is_dir($folder)) {
        mkdir($folder, 0755, true);
    }
    $fileName = uniqid('cv_') . '.pdf';
    file_put_contents(
        $folder . '/' . $fileName,
        makeDemoPdf(['Curriculum Vitae', '', $applicantName, 'Demo CV generated for the viva walkthrough.'])
    );
    return $fileName;
}

$createdUserEmails = [];
$createdResumeFiles = [];
$createdVacancyTitles = [];
$demoPassword = 'Demo@1234';

// --- 1. Find an existing HR/Admin account to own the new vacancies and to be
//        the "changed by" person for stage moves (an applicant can't move their
//        own application forward - only HR/Admin can). ---
$staff = $db->query("SELECT id, role FROM users WHERE role IN ('hr', 'admin') AND is_approved = 1 ORDER BY (role = 'hr') DESC, id ASC LIMIT 1")->fetch();
if ($staff === false) {
    echo "No approved HR or Admin account exists yet. Create one first, e.g.:\n";
    echo "  php database/seed.php hr@jobtrack.lk Demo@1234 \"HR Manager\" hr\n";
    exit(1);
}
$staffId = $staff['id'];
echo "Using existing " . $staff['role'] . " (user id $staffId) as the approver / stage-mover.\n\n";

// --- 2. Applicants: 2 pending (to demo the approval queue), 6 approved. ---
function createApplicant($name, $email, $password, $approved)
{
    global $createdUserEmails, $demoPassword;
    if (User::emailExists($email)) {
        echo "  [skip] $email already exists.\n";
        return User::findByEmail($email)['id'];
    }
    $employeeId = $approved ? User::nextEmployeeId('applicant') : null;
    $id = User::create($name, $email, $password, 'applicant', $employeeId, $approved ? 1 : 0);
    $createdUserEmails[] = $email;
    echo '  [ok] ' . $name . ' <' . $email . '> ' . ($approved ? "approved, Employee ID: $employeeId" : '(pending approval)') . "\n";
    return $id;
}

echo "Pending registrations (approve these from the Admin > Users > Pending tab):\n";
createApplicant('Sanduni Rajapaksha', 'sanduni.rajapaksha@example.com', $demoPassword, false);
createApplicant('Tharindu Gunawardena', 'tharindu.gunawardena@example.com', $demoPassword, false);

echo "\nApproved applicants (can log in with their Employee ID right away):\n";
$kasunId = createApplicant('Kasun Perera', 'kasun.perera@example.com', $demoPassword, true);
$dilaniId = createApplicant('Dilani Fernando', 'dilani.fernando@example.com', $demoPassword, true);
$nuwanId = createApplicant('Nuwan Jayasuriya', 'nuwan.jayasuriya@example.com', $demoPassword, true);
$chathurikaId = createApplicant('Chathurika Wickramasinghe', 'chathurika.wickramasinghe@example.com', $demoPassword, true);
$ruwanId = createApplicant('Ruwan Bandara', 'ruwan.bandara@example.com', $demoPassword, true);
$isharaId = createApplicant('Ishara Silva', 'ishara.silva@example.com', $demoPassword, true);

// --- 3. A few extra open vacancies. ---
function createVacancy($title, $department, $description, $requirements, $createdBy)
{
    global $db, $createdVacancyTitles;
    $existing = $db->prepare('SELECT id FROM vacancies WHERE title = :title LIMIT 1');
    $existing->execute(['title' => $title]);
    $row = $existing->fetch();
    if ($row !== false) {
        echo "  [skip] Vacancy \"$title\" already exists.\n";
        return $row['id'];
    }
    $id = Vacancy::create([
        'title' => $title,
        'department' => $department,
        'description' => $description,
        'requirements' => $requirements,
    ], $createdBy);
    $createdVacancyTitles[] = $title;
    echo "  [ok] $title ($department)\n";
    return $id;
}

echo "\nNew vacancies:\n";
$marketingId = createVacancy(
    'Marketing Executive',
    'Marketing',
    'Plan and run digital marketing campaigns, manage our social media presence, and support the employer-branding side of recruitment.',
    '2+ years in digital marketing, familiarity with social media analytics, good written English and Sinhala.',
    $staffId
);
$networkId = createVacancy(
    'Network Engineer',
    'Information Technology',
    'Maintain and monitor the company network and VPN infrastructure across our Colombo and regional offices.',
    'Diploma/Degree in Networking or related field, CCNA preferred, on-call availability.',
    $staffId
);
$accountsId = createVacancy(
    'Accounts Executive',
    'Finance',
    'Handle day-to-day accounts payable/receivable, assist with monthly closing, and support the Finance Analyst team.',
    '1+ years in an accounts/finance role, comfortable with Excel, AAT or equivalent a plus.',
    $staffId
);

// Also look up the existing vacancies mentioned in the UI so applications can be spread across them.
function findVacancyIdByTitle($title)
{
    global $db;
    $stmt = $db->prepare('SELECT id FROM vacancies WHERE title = :title LIMIT 1');
    $stmt->execute(['title' => $title]);
    $row = $stmt->fetch();
    return $row === false ? null : $row['id'];
}
$webDevId = findVacancyIdByTitle('Junior Web Developer');
$financialAnalystId = findVacancyIdByTitle('Financial Analyst');

// --- 4. Applications, each pushed through different stages with notes. ---
function applyAndProgress($vacancyId, $applicantId, $coverLetter, $applicantName, $stageNotes, $staffId)
{
    global $createdResumeFiles;
    if ($vacancyId === null || $applicantId === null) {
        echo "  [skip] missing vacancy or applicant for $applicantName.\n";
        return;
    }
    if (Application::existsActiveForVacancyAndApplicant($vacancyId, $applicantId)) {
        echo "  [skip] $applicantName already applied to this vacancy.\n";
        return;
    }

    $resumeFile = saveDemoResume($applicantName);
    $createdResumeFiles[] = $resumeFile;

    $applicationId = Application::create($vacancyId, $applicantId, $resumeFile, $coverLetter);
    echo "  [ok] $applicantName applied (application id $applicationId)\n";

    foreach ($stageNotes as $step) {
        [$status, $note] = $step;
        if ($status === 'Withdrawn') {
            Application::withdraw($applicationId, $applicantId); // uses the applicant's own withdraw note
        } else {
            Application::changeStatus($applicationId, $status, $staffId, $note);
        }
        echo "      -> $status: $note\n";
    }
}

echo "\nApplications (moved through stages with real notes in the history log):\n";

applyAndProgress(
    $webDevId,
    $kasunId,
    'I am excited to apply for the Junior Web Developer role. I recently completed an internship at a Colombo-based software company building PHP and JavaScript features, and I am keen to keep growing as a developer with your team.',
    'Kasun Perera',
    [
        ['Screening', 'Strong portfolio and relevant internship experience - moving to screening.'],
        ['InterviewScheduled', 'Screening call went well, clear understanding of PHP/JS fundamentals. Panel interview booked for next week.'],
        ['InterviewCompleted', 'Interview completed - good problem-solving approach and communicated clearly under pressure.'],
        ['DecisionPending', 'Shortlisted. Waiting on final sign-off from the IT Manager before making an offer.'],
        ['Offered', 'Offer approved - strong technical fundamentals and fast learner. Proceeding with offer letter.'],
    ],
    $staffId
);

applyAndProgress(
    $financialAnalystId,
    $dilaniId,
    'I would like to apply for the Financial Analyst position. I have two years of experience in financial reporting and Excel-based modelling at a local audit firm and believe I can add value to your Finance team.',
    'Dilani Fernando',
    [
        ['Screening', 'CV shows solid reporting experience - shortlisted for a screening call.'],
        ['InterviewScheduled', 'Screening call confirmed relevant experience. Interview scheduled with the Finance Manager.'],
        ['InterviewCompleted', 'Interview completed - good communication, but modelling answers were a bit surface-level.'],
        ['DecisionPending', 'Comparing against another shortlisted candidate before deciding.'],
        ['Rejected', 'Not proceeding this time - another candidate had stronger Excel financial-modelling experience.'],
    ],
    $staffId
);

applyAndProgress(
    findVacancyIdByTitle('HR Assistant'),
    $nuwanId,
    'I am applying for the HR Assistant role. I recently completed my HRM diploma and have volunteered with a university career fair team, coordinating interviews and communicating with candidates.',
    'Nuwan Jayasuriya',
    [
        ['Screening', 'CV shortlisted based on relevant HRM coursework and volunteering experience.'],
    ],
    $staffId
);

applyAndProgress(
    $networkId,
    $chathurikaId,
    'I would like to apply for the Network Engineer position. I hold a Diploma in Networking and have hands-on CCNA lab experience, and I am looking to move into a full-time networking role.',
    'Chathurika Wickramasinghe',
    [
        ['Withdrawn', null],
    ],
    $staffId
);

applyAndProgress(
    $marketingId,
    $ruwanId,
    'I am interested in the Marketing Executive role. I currently manage social media content for a small retail brand and would love to bring that experience to a larger, more structured marketing team.',
    'Ruwan Bandara',
    [],
    $staffId
);

applyAndProgress(
    $accountsId,
    $isharaId,
    'I am applying for the Accounts Executive position. I have been working as a junior accounts assistant for the past year, handling invoicing and reconciliations, and I am studying towards my AAT qualification.',
    'Ishara Silva',
    [
        ['Screening', 'Relevant accounts experience and studying AAT - moving to screening.'],
        ['InterviewScheduled', 'Screening call went well. Interview scheduled with the Finance team.'],
    ],
    $staffId
);

// --- Summary ---
echo "\n======================================================================\n";
echo "Demo data ready. Login is always by Employee ID (not email), e.g.:\n";
echo "  Employee ID: (shown above next to each approved applicant)\n";
echo "  Password:    $demoPassword\n";
echo "\nTo remove this data afterwards, run database/demo_cleanup.php,\n";
echo "or manually delete (in this order, to respect foreign keys):\n";
echo "  application_stage_history -> applications -> vacancies (the 3 new ones) -> users (the " . (count($createdUserEmails)) . " new applicants)\n";
echo "New applicant emails: " . implode(', ', $createdUserEmails) . "\n";
echo "New vacancy titles: " . implode(', ', $createdVacancyTitles) . "\n";
echo "Demo resume files (in storage/resumes/): " . implode(', ', $createdResumeFiles) . "\n";
