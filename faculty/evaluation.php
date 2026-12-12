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

    // Verify this faculty actually has the student bookmarked before updating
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

    header('Location: evaluation.php?student_id=' . $studentId);
    exit;
}

//-----------------------------------------------------------
// Handle grade submission
//-----------------------------------------------------------
if (($_GET['action'] ?? '') === 'save_grades' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId = (int) ($_POST['student_id'] ?? 0);
    $grades    = $_POST['grades'] ?? [];

    // Verify permission again
    $stmt = $pdo->prepare("SELECT 1 FROM faculty_student_bookmarks WHERE student_id = ? AND faculty_id = ?");
    $stmt->execute([$studentId, $facultyId]);

    if (!$stmt->fetch()) {
        $_SESSION['alert'] = 'Access denied. You have not bookmarked this student.';
        header('Location: evaluation.php');
        exit;
    }

    // Resolve student's curriculum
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

    header('Location: evaluation.php?student_id=' . $studentId);
    exit;
}

//-----------------------------------------------------------
// Load bookmarked students dropdown
//-----------------------------------------------------------
$stmt = $pdo->prepare("
    SELECT s.student_id, s.student_school_id, s.student_first_name, s.student_last_name
    FROM students s
    JOIN faculty_student_bookmarks b ON s.student_id = b.student_id
    WHERE b.faculty_id = ?
    ORDER BY s.student_last_name, s.student_first_name
");
$stmt->execute([$facultyId]);
$bookmarkedStudents = $stmt->fetchAll();

//-----------------------------------------------------------
// Load selected student data and grades
//-----------------------------------------------------------
$selectedStudentId = (int) ($_GET['student_id'] ?? 0);
$selectedStudent   = null;
$groupedSubjects   = [];
$existingGrades    = [];

if ($selectedStudentId > 0) {
    // Verify permission and fetch data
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
            SELECT cs.year_level, cs.semester, sub.subject_id, sub.subject_code, sub.subject_title, sub.subject_units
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
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
        .app-bar { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 20px; background: var(--surface); box-shadow: var(--shadow); position: sticky; top: 0; z-index: 10; }
        .app-bar h1 { font-size: 1.125rem; font-weight: 500; margin: 0; display: flex; align-items: center; gap: 10px; }
        .app-bar a { display: inline-flex; align-items: center; gap: 6px; color: var(--primary); text-decoration: none; font-size: .875rem; }
        .app-bar a:hover { text-decoration: underline; }
        .app-bar .material-icons { font-size: 20px; }
        main { max-width: 1100px; margin: 0 auto; padding: 24px 20px 48px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; font: inherit; font-size: .875rem; cursor: pointer; border: none; border-radius: var(--radius); padding: 8px 16px; background: var(--primary); color: #fff; text-decoration: none; transition: opacity .15s ease; }
        .btn:hover { opacity: .9; }
        .btn.secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); box-shadow: var(--shadow); }
        .btn.small { padding: 5px 10px; font-size: .8125rem; }
        .btn .material-icons { font-size: 18px; }
        .toolbar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 16px; margin-bottom: 16px; }
        .toolbar .field { display: flex; flex-direction: column; gap: 6px; min-width: 300px; }
        .toolbar label { font-size: .8125rem; font-weight: 500; color: var(--muted); }
        .toolbar select { font: inherit; font-size: .875rem; padding: 8px 12px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .toolbar select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 24px; margin-bottom: 16px; }
        .table-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: .8125rem; table-layout: fixed; }
        thead th { text-align: left; padding: 12px 16px; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--border); white-space: nowrap; background: #fafafa; width: 20%; }
        tbody td { padding: 10px 16px; border-bottom: 1px solid var(--border); vertical-align: middle; word-wrap: break-word; }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #fafafa; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .75rem; }
        .empty-row td, .empty-state { text-align: center; padding: 40px 16px; color: var(--muted); }
        .empty-state { background: var(--surface); border: 1px dashed var(--border); border-radius: var(--radius); }
        .empty-state .material-icons { font-size: 40px; color: #bdbdbd; display: block; margin: 0 auto 8px; }
        .student-header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px; }
        .student-id { display: flex; flex-direction: column; gap: 2px; }
        .student-id .name { font-size: 1.125rem; font-weight: 500; }
        .student-id .meta { font-size: .8125rem; color: var(--muted); }
        .year-form { display: flex; align-items: center; gap: 8px; }
        .year-form select { font: inherit; font-size: .875rem; padding: 6px 10px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .year-form select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        .group-header { display: flex; align-items: center; justify-content: space-between; background: #f5f5f5; border: 1px solid var(--border); border-radius: var(--radius) var(--radius) 0 0; padding: 10px 16px; font-size: .8125rem; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; margin-top: 20px; }
        .group-header:first-child { margin-top: 0; }
        .group-header + .table-card { border-top-left-radius: 0; border-top-right-radius: 0; border-top: none; }
        .grade-input { width: 100%; max-width: 80px; font: inherit; font-size: .875rem; text-align: center; font-weight: 600; padding: 6px 8px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .grade-input:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        .status { font-size: .75rem; font-weight: 600; white-space: nowrap; }
        .status.passed { color: var(--success); }
        .status.failed { color: var(--danger); }
        .status.inc { color: var(--primary); }
        .status.ungraded { color: var(--muted); font-style: italic; font-weight: 400; }
        .form-actions { display: flex; align-items: center; gap: 12px; margin-top: 24px; padding-top: 16px; border-top: 1px solid var(--border); }
    </style>
</head>
<body>

    <header class="app-bar">
        <h1><span class="material-icons">grading</span> Evaluation Workspace</h1>
        <a href="students.php"><span class="material-icons">arrow_back</span> Back to Directory</a>
    </header>

    <main>
        <form class="toolbar" method="GET" action="evaluation.php">
            <div class="field">
                <label for="student_id">Select Student to Evaluate</label>
                <select id="student_id" name="student_id" onchange="this.form.submit()">
                    <option value="0">-- Choose from your bookmarks --</option>
                    <?php foreach ($bookmarkedStudents as $s): ?>
                        <?php $label = $s['student_school_id'] . ' - ' . $s['student_last_name'] . ', ' . $s['student_first_name']; ?>
                        <option value="<?= $s['student_id'] ?>" <?= $selectedStudentId == $s['student_id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>

        <?php if (empty($bookmarkedStudents)): ?>
            <div class="empty-state">
                <span class="material-icons">bookmark_border</span>
                You haven't bookmarked any students yet.<br>
                <a href="students.php" style="color:var(--primary); margin-top:8px; display:inline-block;">Go to Directory to Bookmark</a>
            </div>
        <?php elseif ($selectedStudentId === 0 || !$selectedStudent): ?>
            <div class="empty-state">
                <span class="material-icons">person_search</span>
                Select a bookmarked student from the dropdown above to begin.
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

            <?php if (empty($groupedSubjects)): ?>
                <div class="empty-state">
                    <span class="material-icons">menu_book</span> No subjects found in this student's curriculum.
                </div>
            <?php else: ?>
                <form method="POST" action="evaluation.php?action=save_grades">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                    <input type="hidden" name="student_id" value="<?= $selectedStudentId ?>">

                    <?php foreach ($groupedSubjects as $groupName => $subjectsList): ?>
                        <div class="group-header">
                            <span><?= htmlspecialchars($groupName) ?></span>
                            <span>
                                <?php $totalUnits = 0; foreach ($subjectsList as $s) { $totalUnits += (int) $s['subject_units']; } ?>
                                <?= $totalUnits ?> units
                            </span>
                        </div>

                        <div class="table-card">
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
                        </div>
                    <?php endforeach; ?>

                    <div class="form-actions">
                        <button type="submit" class="btn"><span class="material-icons">save</span> Save Grades</button>
                        <a href="evaluation.php" class="btn secondary"><span class="material-icons">close</span> Cancel</a>
                    </div>
                </form>
            <?php endif; ?>

        <?php endif; ?>

        <?php if (isset($_SESSION['alert'])): ?>
            <script>alert(<?= json_encode($_SESSION['alert']) ?>);</script>
            <?php unset($_SESSION['alert']); ?>
        <?php endif; ?>
    </main>

    <script>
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
    </script>
</body>
</html>