<?php
require '../config/config.php';
requireRole('faculty');
requireCsrfToken();

// 1. Get the actual Faculty ID
$facultyId = (int) ($_SESSION['faculty_id'] ?? 0);
if ($facultyId <= 0 && isset($_SESSION['user_id'])) {
    $stmt = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $facultyId = (int) $stmt->fetchColumn();
}

//-----------------------------------------------------------
// Handle year level update
//-----------------------------------------------------------
if (($_GET['action'] ?? '') === 'update_year' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId   = (int) ($_POST['student_id'] ?? 0);
    $newYear     = $_POST['student_year_level'] ?? '';
    $allowedYears = ['1st Year', '2nd Year', '3rd Year', '4th Year'];

    $stmt = $pdo->prepare("SELECT 1 FROM faculty_student_bookmarks WHERE student_id = ? AND faculty_id = ?");
    $stmt->execute([$studentId, $facultyId]);
    
    if ($stmt->fetch() && $studentId > 0 && in_array($newYear, $allowedYears, true)) {
        $stmt = $pdo->prepare("UPDATE students SET student_year_level = ? WHERE student_id = ?");
        $stmt->execute([$newYear, $studentId]);
        logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'update-student-year-ID-' . $studentId, 'success');
        $_SESSION['alert'] = 'Student year level updated.';
    } else {
        $_SESSION['alert'] = 'Invalid request or you do not have permission to evaluate this student.';
    }

    header('Location: evaluation.php?student_id=' . $studentId . '&tab=grades');
    exit;
}

//-----------------------------------------------------------
// Handle grade submission
//-----------------------------------------------------------
if (($_GET['action'] ?? '') === 'save_grades' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId = (int) ($_POST['student_id'] ?? 0);
    $grades    = $_POST['grades'] ?? [];

    $stmt = $pdo->prepare("SELECT 1 FROM faculty_student_bookmarks WHERE student_id = ? AND faculty_id = ?");
    $stmt->execute([$studentId, $facultyId]);

    if (!$stmt->fetch()) {
        $_SESSION['alert'] = 'Access denied. You have not bookmarked this student.';
        header('Location: evaluation.php');
        exit;
    }

    $stmt = $pdo->prepare("SELECT curriculum_id FROM students WHERE student_id = ?");
    $stmt->execute([$studentId]);
    $studentCurriculumId = (int) $stmt->fetchColumn();

    if ($studentId > 0 && $studentCurriculumId > 0 && !empty($grades)) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO student_grades (student_id, curriculum_id, subject_id, grade, status)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE grade = VALUES(grade), status = VALUES(status)
            ");

            foreach ($grades as $subjectId => $gradeValue) {
                $gradeValue = trim($gradeValue);
                $status = 'ungraded';
                $gradeDbValue = null;

                if ($gradeValue !== '') {
                    if (strtoupper($gradeValue) === 'INC') {
                        $gradeDbValue = null;
                        $status = 'enrolled';
                    } else {
                        $gradeDbValue = (float) $gradeValue;
                        $status = ($gradeDbValue <= 3.00) ? 'passed' : 'failed';
                    }
                }
                $stmt->execute([$studentId, $studentCurriculumId, (int) $subjectId, $gradeDbValue, $status]);
            }

            $pdo->commit();
            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'update-grades-student-ID-' . $studentId, 'success');
            $_SESSION['alert'] = 'Grades updated successfully.';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['alert'] = 'Error updating grades: ' . $e->getMessage();
        }
    }

    header('Location: evaluation.php?student_id=' . $studentId . '&tab=grades');
    exit;
}

//-----------------------------------------------------------
// Load selected student data, grades, and course plan logic
//-----------------------------------------------------------
$selectedStudentId = (int) ($_GET['student_id'] ?? 0);
$activeTab = $_GET['tab'] ?? 'grades';
$selectedStudent = null;
$groupedSubjects = [];
$existingGrades = [];
$coursePlanData = [];

if ($selectedStudentId > 0) {
    $stmt = $pdo->prepare("
        SELECT s.*, c.curriculum_name
        FROM students s
        JOIN faculty_student_bookmarks b ON s.student_id = b.student_id
        LEFT JOIN curriculums c ON s.curriculum_id = c.curriculum_id
        WHERE s.student_id = ? AND b.faculty_id = ?
    ");
    $stmt->execute([$selectedStudentId, $facultyId]);
    $selectedStudent = $stmt->fetch();

    if ($selectedStudent && $selectedStudent['curriculum_id']) {
        $stmt = $pdo->prepare("
            SELECT cs.year_level, cs.semester, sub.subject_id, sub.subject_code, sub.subject_title, sub.subject_units, sub.subject_type
            FROM curriculum_subjects cs
            JOIN subjects sub ON cs.subject_id = sub.subject_id
            WHERE cs.curriculum_id = ?
            ORDER BY cs.year_level, cs.semester, sub.subject_code
        ");
        $stmt->execute([$selectedStudent['curriculum_id']]);
        $subjects = $stmt->fetchAll();

        foreach ($subjects as $s) {
            $groupedSubjects[$s['year_level'] . ' - ' . $s['semester']][] = $s;
        }

        $stmt = $pdo->prepare("SELECT subject_id, grade FROM student_grades WHERE student_id = ?");
        $stmt->execute([$selectedStudentId]);
        $existingGrades = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Course Plan Logic
        $subjectGradeMap = [];
        $allMajorsPassed = true;

        foreach ($subjects as $sub) {
            $subjectGradeMap[$sub['subject_id']] = $existingGrades[$sub['subject_id']] ?? null;
            if ($sub['subject_type'] === 'major') {
                $g = $existingGrades[$sub['subject_id']] ?? null;
                if ($g === null || (float)$g > 3.00) {
                    $allMajorsPassed = false;
                }
            }
        }

        $stmt = $pdo->prepare("
            SELECT sp.subject_id, sp.prerequisite_subject_id, s.subject_code
            FROM subject_prerequisites sp
            JOIN curriculum_subjects cs ON sp.subject_id = cs.subject_id
            JOIN subjects s ON sp.prerequisite_subject_id = s.subject_id
            WHERE cs.curriculum_id = ?
        ");
        $stmt->execute([$selectedStudent['curriculum_id']]);
        $prereqs = $stmt->fetchAll();
        
        $prereqMap = [];
        foreach ($prereqs as $p) {
            $prereqMap[$p['subject_id']][] = (int)$p['prerequisite_subject_id'];
        }

        $stmt = $pdo->prepare("SELECT subject_id, rule_type, rule_value FROM subject_rules");
        $stmt->execute();
        $rules = $stmt->fetchAll();
        
        $ruleMap = [];
        foreach ($rules as $r) {
            $ruleMap[$r['subject_id']] = ['type' => $r['rule_type'], 'value' => $r['rule_value']];
        }

        $yearRank = ['1st Year' => 1, '2nd Year' => 2, '3rd Year' => 3, '4th Year' => 4];
        $currentYearRank = $yearRank[$selectedStudent['student_year_level']] ?? 1;

        foreach ($subjects as $sub) {
            $grade = $existingGrades[$sub['subject_id']] ?? null;
            $subId = $sub['subject_id'];
            $isEligible = false;
            $type = 'New';

            if ($grade !== null && (float)$grade <= 3.00) continue; 

            if ($grade !== null && (float)$grade > 3.00) {
                $isEligible = true;
                $type = 'Retake';
            } elseif ($grade === null) {
                if ($yearRank[$sub['year_level']] <= $currentYearRank) {
                    $prereqMet = true;

                    if (isset($prereqMap[$subId])) {
                        foreach ($prereqMap[$subId] as $reqId) {
                            $reqGrade = $subjectGradeMap[$reqId] ?? null;
                            if ($reqGrade === null || (float)$reqGrade > 3.00) {
                                $prereqMet = false;
                                break;
                            }
                        }
                    }

                    if ($prereqMet && isset($ruleMap[$subId])) {
                        $rule = $ruleMap[$subId];
                        if ($rule['type'] === 'year_standing') {
                            if ($rule['value'] === '3rd year standing' && $currentYearRank < 3) {
                                $prereqMet = false; 
                            }
                            if ($rule['value'] === '4th year standing' && $currentYearRank < 4) {
                                $prereqMet = false; 
                            }
                        } elseif ($rule['type'] === 'major_requirement' && !$allMajorsPassed) {
                            $prereqMet = false; 
                        }
                    }

                    if ($prereqMet) $isEligible = true;
                }
            }

            if ($isEligible) {
                $planKey = $sub['year_level'] . ' - ' . $sub['semester'];
                if (!isset($coursePlanData[$planKey])) $coursePlanData[$planKey] = [];
                $coursePlanData[$planKey][] = [
                    'code' => $sub['subject_code'],
                    'title' => $sub['subject_title'],
                    'units' => (int)$sub['subject_units'],
                    'type' => $type,
                    'subject_type' => $sub['subject_type']
                ];
            }
        }
    }
}

$yearLevels = ['1st Year', '2nd Year', '3rd Year', '4th Year'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Evaluation Workspace</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">
    <style>
        :root { --bg: #f5f5f5; --surface: #ffffff; --text: #212121; --muted: #757575; --primary: #1976d2; --danger: #d32f2f; --success: #2e7d32; --border: #e0e0e0; --shadow: 0 1px 3px rgba(0,0,0,.12), 0 1px 2px rgba(0,0,0,.08); --radius: 8px; }
        * { box-sizing: border-box; }
        
        /* One-Screen Layout */
        html, body { height: 100%; margin: 0; overflow: hidden; }
        body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; display: flex; flex-direction: column; }
        
        .app-bar { flex-shrink: 0; display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 20px; background: var(--surface); box-shadow: var(--shadow); position: sticky; top: 0; z-index: 10; }
        .app-bar h1 { font-size: 1.125rem; font-weight: 500; margin: 0; display: flex; align-items: center; gap: 10px; }
        .app-bar a { display: inline-flex; align-items: center; gap: 6px; color: var(--primary); text-decoration: none; font-size: .875rem; }
        .app-bar a:hover { text-decoration: underline; }
        .app-bar .material-icons { font-size: 20px; }
        
        main { flex: 1; display: flex; flex-direction: column; min-height: 0; width: 100%; max-width: 1100px; margin: 0 auto; padding: 16px 20px; }
        
        .btn { display: inline-flex; align-items: center; gap: 6px; font: inherit; font-size: .875rem; cursor: pointer; border: none; border-radius: var(--radius); padding: 8px 16px; background: var(--primary); color: #fff; text-decoration: none; transition: opacity .15s ease; }
        .btn:hover { opacity: .9; }
        .btn.secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); box-shadow: var(--shadow); }
        .btn.small { padding: 5px 10px; font-size: .8125rem; }
        .btn .material-icons { font-size: 18px; }
        
        .tabs { flex-shrink: 0; display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid var(--border); margin-bottom: 16px; }
        .tabs a { display: inline-flex; align-items: center; gap: 6px; padding: 10px 16px; font-size: .875rem; font-weight: 500; color: var(--muted); text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; border-radius: var(--radius) var(--radius) 0 0; }
        .tabs a:hover { color: var(--text); background: #fafafa; }
        .tabs a.active { color: var(--primary); border-bottom-color: var(--primary); }
        .tabs a .material-icons { font-size: 18px; }
        
        .card { flex-shrink: 0; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 16px 24px; margin-bottom: 16px; }
        .student-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; }
        .student-id { display: flex; flex-direction: column; gap: 2px; }
        .student-id .name { font-size: 1.125rem; font-weight: 500; }
        .student-id .meta { font-size: .8125rem; color: var(--muted); }
        .year-form { display: flex; align-items: center; gap: 8px; }
        .year-form select { font: inherit; font-size: .875rem; padding: 6px 10px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .year-form select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        
        /* Scrollable Content Area */
        .content-area { flex: 1; min-height: 0; display: flex; flex-direction: column; }
        .table-scroll { flex: 1; min-height: 0; overflow-y: auto; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); margin-bottom: 16px; padding-bottom: 20px; }
        
        table { width: 100%; border-collapse: collapse; font-size: .8125rem; table-layout: fixed; }
        thead th { text-align: left; padding: 12px 16px; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--border); white-space: nowrap; background: #fafafa; width: 20%; position: sticky; top: 0; z-index: 2; }
        tbody td { padding: 10px 16px; border-bottom: 1px solid var(--border); vertical-align: middle; word-wrap: break-word; }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #fafafa; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .75rem; }
        .empty-row td, .empty-state { text-align: center; padding: 40px 16px; color: var(--muted); }
        .empty-state { background: var(--surface); border: 1px dashed var(--border); border-radius: var(--radius); }
        .empty-state .material-icons { font-size: 40px; color: #bdbdbd; display: block; margin: 0 auto 8px; }
        
        .group-header { display: flex; align-items: center; justify-content: space-between; background: #f5f5f5; border: 1px solid var(--border); border-bottom: none; padding: 10px 16px; font-size: .8125rem; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; margin-top: 16px; }
        .group-header:first-child { margin-top: 0; }
        
        .grade-input { width: 100%; max-width: 80px; font: inherit; font-size: .875rem; text-align: center; font-weight: 600; padding: 6px 8px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .grade-input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        .status { font-size: .75rem; font-weight: 600; white-space: nowrap; }
        .status.passed { color: var(--success); }
        .status.failed { color: var(--danger); }
        .status.inc { color: var(--primary); }
        .status.ungraded { color: var(--muted); font-style: italic; font-weight: 400; }
        
        /* FAB */
        .fab { position: fixed; bottom: 30px; right: 30px; display: flex; align-items: center; gap: 8px; background: var(--primary); color: white; border: none; border-radius: 50px; padding: 14px 24px; font-size: 1rem; font-weight: 600; cursor: pointer; box-shadow: 0 4px 12px rgba(25,118,210,.4); z-index: 1000; transition: transform .15s ease, box-shadow .15s ease; }
        .fab:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(25,118,210,.5); }
        .fab .material-icons { font-size: 22px; }
        
        /* Course Plan Styles */
        .plan-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 16px; padding: 16px; }
        .plan-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; height: fit-content; }
        .plan-card-header { background: #fafafa; padding: 12px 16px; border-bottom: 1px solid var(--border); font-weight: 600; display: flex; justify-content: space-between; }
        .plan-list { list-style: none; margin: 0; padding: 0; }
        .plan-list li { padding: 12px 16px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; }
        .plan-list li:last-child { border-bottom: none; }
        .plan-list li.retake { background: #fff3cd; }
        .plan-subject { display: flex; flex-direction: column; }
        .plan-code { font-weight: bold; font-family: ui-monospace, monospace; font-size: .8125rem; }
        .plan-title { font-size: .75rem; color: var(--muted); }
        .badge { display: inline-block; padding: 2px 6px; border-radius: 4px; font-size: 10px; font-weight: bold; text-transform: uppercase; }
        .badge-core { background: #ffecb3; color: #ff8f00; }
        .badge-major { background: #bbdefb; color: #1565c0; }
        .badge-gen { background: #e0e0e0; color: #616161; }
    </style>
</head>
<body>

    <header class="app-bar">
        <h1><span class="material-icons">grading</span> Evaluation Workspace</h1>
        <a href="students.php"><span class="material-icons">arrow_back</span> Back to Directory</a>
    </header>

    <main>
        <?php if ($selectedStudentId === 0 || !$selectedStudent): ?>
            <div class="empty-state" style="margin-top: 20px;">
                <span class="material-icons">person_search</span>
                No student selected.<br>
                <a href="students.php" style="color:var(--primary); margin-top:8px; display:inline-block;">Return to Directory to select a student</a>
            </div>
        <?php else: ?>

            <div class="card">
                <div class="student-header">
                    <div class="student-id">
                        <span class="name">
                            <?= htmlspecialchars($selectedStudent['student_first_name']) ?>
                            <?= !empty($selectedStudent['student_middle_name']) ? htmlspecialchars($selectedStudent['student_middle_name']) . ' ' : '' ?>
                            <?= htmlspecialchars($selectedStudent['student_last_name']) ?>
                        </span>
                        <span class="meta">
                            <?= htmlspecialchars($selectedStudent['student_school_id']) ?> · <?= htmlspecialchars($selectedStudent['curriculum_name'] ?? 'No curriculum') ?>
                        </span>
                    </div>

                    <form class="year-form" method="POST" action="evaluation.php?action=update_year">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                        <input type="hidden" name="student_id" value="<?= $selectedStudentId ?>">
                        <label for="student_year_level" style="font-size:.8125rem; font-weight:500; color:var(--muted);">Year Level</label>
                        <select id="student_year_level" name="student_year_level">
                            <?php foreach ($yearLevels as $y): ?>
                                <option value="<?= $y ?>" <?= $selectedStudent['student_year_level'] === $y ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn small"><span class="material-icons">save</span> Update</button>
                    </form>
                </div>
            </div>

            <nav class="tabs">
                <a href="evaluation.php?student_id=<?= $selectedStudentId ?>&tab=grades" class="<?= $activeTab === 'grades' ? 'active' : '' ?>">
                    <span class="material-icons">edit_document</span> Grade Sheet
                </a>
                <a href="evaluation.php?student_id=<?= $selectedStudentId ?>&tab=plan" class="<?= $activeTab === 'plan' ? 'active' : '' ?>">
                    <span class="material-icons">map</span> Course Plan / Next Enrollment
                </a>
            </nav>

            <!-- TAB: GRADE SHEET -->
            <?php if ($activeTab === 'grades'): ?>
                <?php if (empty($groupedSubjects)): ?>
                    <div class="empty-state">
                        <span class="material-icons">menu_book</span> No subjects found in this student's curriculum.
                    </div>
                <?php else: ?>
                    <form method="POST" action="evaluation.php?action=save_grades" id="gradeForm" class="content-area">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                        <input type="hidden" name="student_id" value="<?= $selectedStudentId ?>">

                        <div class="table-scroll">
                            <?php foreach ($groupedSubjects as $groupName => $subjectsList): ?>
                                <div class="group-header">
                                    <span><?= htmlspecialchars($groupName) ?></span>
                                    <span>
                                        <?php $totalUnits = 0; foreach ($subjectsList as $s) { $totalUnits += (int) $s['subject_units']; } ?>
                                        <?= $totalUnits ?> units
                                    </span>
                                </div>

                                <table>
                                    <thead>
                                        <tr>
                                            <th>Code</th>
                                            <th>Descriptive Title</th>
                                            <th>Units</th>
                                            <th>Grade</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($subjectsList as $sub):
                                            $grade = $existingGrades[$sub['subject_id']] ?? '';
                                            $statusText = 'Ungraded'; $statusClass = 'ungraded';
                                            if ($grade !== '') {
                                                if (strtoupper((string) $grade) === 'INC') { $statusText = 'Incomplete'; $statusClass = 'inc'; } 
                                                elseif ((float) $grade <= 3.00) { $statusText = 'Passed'; $statusClass = 'passed'; } 
                                                else { $statusText = 'Failed'; $statusClass = 'failed'; }
                                            }
                                        ?>
                                            <tr>
                                                <td class="mono"><strong><?= htmlspecialchars($sub['subject_code']) ?></strong></td>
                                                <td><?= htmlspecialchars($sub['subject_title']) ?></td>
                                                <td><?= htmlspecialchars($sub['subject_units']) ?></td>
                                                <td>
                                                    <input type="text" class="grade-input" name="grades[<?= $sub['subject_id'] ?>]" value="<?= htmlspecialchars((string) $grade) ?>" placeholder="1.0 – 5.0" maxlength="4" autocomplete="off" data-subject-id="<?= $sub['subject_id'] ?>">
                                                </td>
                                                <td class="status <?= $statusClass ?>" id="status-<?= $sub['subject_id'] ?>"><?= $statusText ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            <?php endforeach; ?>
                        </div>

                        <button type="submit" class="fab">
                            <span class="material-icons">save</span>
                            Save Grades
                        </button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>

            <!-- TAB: COURSE PLAN -->
            <?php if ($activeTab === 'plan'): ?>
                <div class="table-scroll">
                    <div class="plan-grid">
                        <?php if (empty($coursePlanData)): ?>
                            <div class="empty-state" style="grid-column: 1 / -1; margin: 16px;">
                                <span class="material-icons">check_circle</span>
                                No eligible subjects found for enrollment. The student may have completed all requirements, or year standing/prerequisites are unmet.
                            </div>
                        <?php else: ?>
                            <?php foreach ($coursePlanData as $semesterName => $planSubjects): 
                                $totalUnits = 0;
                                foreach ($planSubjects as $p) { $totalUnits += $p['units']; }
                            ?>
                                <div class="plan-card">
                                    <div class="plan-card-header">
                                        <span><?= htmlspecialchars($semesterName) ?></span>
                                        <span><?= $totalUnits ?> Total Units</span>
                                    </div>
                                    <ul class="plan-list">
                                        <?php foreach ($planSubjects as $sub): 
                                            $isRetake = $sub['type'] === 'Retake';
                                        ?>
                                            <li class="<?= $isRetake ? 'retake' : '' ?>">
                                                <div class="plan-subject">
                                                    <span class="plan-code"><?= htmlspecialchars($sub['code']) ?></span>
                                                    <span class="plan-title"><?= htmlspecialchars($sub['title']) ?></span>
                                                </div>
                                                <div>
                                                    <?php if ($isRetake): ?>
                                                        <span class="badge" style="background:#ffc107; color:#000;">Retake</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-<?= $sub['subject_type'] ?>"><?= htmlspecialchars($sub['subject_type']) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

        <?php endif; ?>

        <?php if (isset($_SESSION['alert'])): ?>
            <script>alert(<?= json_encode($_SESSION['alert']) ?>);</script>
            <?php unset($_SESSION['alert']); ?>
        <?php endif; ?>
    </main>

    <script>
        // Grade input live status update
        document.querySelectorAll('.grade-input').forEach(input => {
            input.addEventListener('input', function () {
                const val = this.value.toUpperCase().trim();
                const statusCell = document.getElementById('status-' + this.dataset.subjectId);
                if (val === '') {
                    statusCell.textContent = 'Ungraded';
                    statusCell.className = 'status ungraded';
                } else if (val === 'INC') {
                    statusCell.textContent = 'Incomplete';
                    statusCell.className = 'status inc';
                } else {
                    const num = parseFloat(val);
                    if (!isNaN(num)) {
                        if (num <= 3.00) {
                            statusCell.textContent = 'Passed';
                            statusCell.className = 'status passed';
                        } else {
                            statusCell.textContent = 'Failed';
                            statusCell.className = 'status failed';
                        }
                    }
                }
            });
        });

        // Arrow Key Navigation
        document.addEventListener('keydown', function(e) {
            if (e.target.classList.contains('grade-input')) {
                let currentInput = e.target;
                let allInputs = Array.from(document.querySelectorAll('.grade-input'));
                let currentIndex = allInputs.indexOf(currentInput);
                let nextIndex = null;

                if (e.key === 'ArrowDown' || e.key === 'Enter') { 
                    e.preventDefault(); 
                    nextIndex = currentIndex + 1; 
                } 
                else if (e.key === 'ArrowUp') { 
                    e.preventDefault(); 
                    nextIndex = currentIndex - 1; 
                }
                else if (e.key === 'ArrowRight' || e.key === 'Tab') { 
                    if (!e.shiftKey) {
                        e.preventDefault(); 
                        nextIndex = currentIndex + 1; 
                    }
                }
                else if (e.key === 'ArrowLeft') { 
                    e.preventDefault(); 
                    nextIndex = currentIndex - 1; 
                }

                if (nextIndex !== null && nextIndex >= 0 && nextIndex < allInputs.length) {
                    allInputs[nextIndex].focus();
                    allInputs[nextIndex].select(); 
                }
            }
        });

        // Ctrl+S to save
        document.addEventListener('keydown', function(e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                const form = document.getElementById('gradeForm');
                if (form) {
                    e.preventDefault();
                    form.submit();
                }
            }
        });
    </script>
</body>
</html>