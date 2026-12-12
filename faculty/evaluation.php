<?php
require '../config/config.php';

requireRole('faculty');
requireCsrfToken();

//-----------------------------------------------------------
// Fetch curriculums
//-----------------------------------------------------------
$stmt = $pdo->query("SELECT * FROM curriculums ORDER BY curriculum_name");
$curriculums = $stmt->fetchAll();

$selectedCurriculumId = (int) ($_GET['curriculum_id'] ?? 0);

//-----------------------------------------------------------
// Fetch students in the selected curriculum
//-----------------------------------------------------------
$students = [];
if ($selectedCurriculumId > 0) {
    $stmt = $pdo->prepare("
        SELECT student_id, student_school_id, student_first_name, student_middle_name,
               student_last_name, student_year_level, student_status
        FROM students
        WHERE curriculum_id = ?
        ORDER BY student_last_name, student_first_name
    ");
    $stmt->execute([$selectedCurriculumId]);
    $students = $stmt->fetchAll();
}

//-----------------------------------------------------------
// Handle year level update
//-----------------------------------------------------------
if (($_GET['action'] ?? '') === 'update_year' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId   = (int) ($_POST['student_id'] ?? 0);
    $newYear     = $_POST['student_year_level'] ?? '';
    $allowedYears = ['1st Year', '2nd Year', '3rd Year', '4th Year'];

    if ($studentId > 0 && in_array($newYear, $allowedYears, true)) {
        $stmt = $pdo->prepare("UPDATE students SET student_year_level = ? WHERE student_id = ?");
        $stmt->execute([$newYear, $studentId]);
        logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'update-student-year-ID-' . $studentId, 'success');
        $_SESSION['alert'] = 'Student year level updated.';
    } else {
        $_SESSION['alert'] = 'Invalid year level update.';
    }

    header('Location: evaluation.php?curriculum_id=' . $selectedCurriculumId);
    exit;
}

//-----------------------------------------------------------
// Handle grade submission
//-----------------------------------------------------------
if (($_GET['action'] ?? '') === 'save_grades' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId = (int) ($_POST['student_id'] ?? 0);
    $grades    = $_POST['grades'] ?? [];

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

    header('Location: evaluation.php?curriculum_id=' . $selectedCurriculumId . '&student_id=' . $studentId);
    exit;
}

//-----------------------------------------------------------
// Load subjects + existing grades for a selected student
//-----------------------------------------------------------
$selectedStudentId = (int) ($_GET['student_id'] ?? 0);
$selectedStudent   = null;
$groupedSubjects   = [];
$existingGrades    = [];

if ($selectedStudentId > 0) {
    $stmt = $pdo->prepare("
        SELECT s.*, c.curriculum_name
        FROM students s
        LEFT JOIN curriculums c ON s.curriculum_id = c.curriculum_id
        WHERE s.student_id = ?
    ");
    $stmt->execute([$selectedStudentId]);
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
    <title>Student Evaluation</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">
    <style>
        :root {
            --bg: #f5f5f5;
            --surface: #ffffff;
            --text: #212121;
            --muted: #757575;
            --primary: #1976d2;
            --danger: #d32f2f;
            --success: #2e7d32;
            --border: #e0e0e0;
            --shadow: 0 1px 3px rgba(0,0,0,.12), 0 1px 2px rgba(0,0,0,.08);
            --radius: 8px;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
        }

        .app-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 12px 20px;
            background: var(--surface);
            box-shadow: var(--shadow);
            position: sticky;
            top: 0;
            z-index: 10;
        }

        .app-bar h1 {
            font-size: 1.125rem;
            font-weight: 500;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .app-bar a {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--primary);
            text-decoration: none;
            font-size: .875rem;
        }

        .app-bar a:hover { text-decoration: underline; }
        .app-bar a:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
        .app-bar .material-icons { font-size: 20px; }

        main {
            max-width: 1100px;
            margin: 0 auto;
            padding: 24px 20px 48px;
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font: inherit;
            font-size: .875rem;
            cursor: pointer;
            border: none;
            border-radius: var(--radius);
            padding: 8px 16px;
            background: var(--primary);
            color: #fff;
            text-decoration: none;
            transition: opacity .15s ease;
        }

        .btn:hover { opacity: .9; }
        .btn:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
        .btn .material-icons { font-size: 18px; }

        .btn.secondary {
            background: var(--surface);
            color: var(--text);
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
        }

        .btn.small {
            padding: 5px 10px;
            font-size: .8125rem;
        }

        /* Toolbar */
        .toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 12px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            padding: 16px;
            margin-bottom: 16px;
        }

        .toolbar .field {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 220px;
        }

        .toolbar label {
            font-size: .8125rem;
            font-weight: 500;
            color: var(--muted);
        }

        .toolbar select {
            font: inherit;
            font-size: .875rem;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: var(--radius);
            background: var(--surface);
            color: var(--text);
        }

        .toolbar select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(25,118,210,.2);
        }

        /* Cards and tables */
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            padding: 24px;
            margin-bottom: 16px;
        }

        .card h2 {
            font-size: 1rem;
            font-weight: 500;
            margin: 0 0 12px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .card h2 .material-icons { font-size: 20px; color: var(--primary); }

        .table-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: .8125rem;
            table-layout: fixed; /* Enforces equal column distribution */
        }

        thead th {
            text-align: left;
            padding: 12px 16px;
            font-weight: 500;
            color: var(--muted);
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
            background: #fafafa;
            width: 20%; /* Divides 5 columns equally */
        }

        tbody td {
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
            word-wrap: break-word; /* Prevents long titles from breaking layout */
        }

        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #fafafa; }

        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .75rem; }
        .nowrap { white-space: nowrap; }

        .empty-row td,
        .empty-state {
            text-align: center;
            padding: 40px 16px;
            color: var(--muted);
        }

        .empty-state {
            background: var(--surface);
            border: 1px dashed var(--border);
            border-radius: var(--radius);
        }

        .empty-state .material-icons {
            font-size: 40px;
            color: #bdbdbd;
            display: block;
            margin: 0 auto 8px;
        }

        /* Student info + year update */
        .student-header {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }

        .student-id {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .student-id .name { font-size: 1.125rem; font-weight: 500; }
        .student-id .meta { font-size: .8125rem; color: var(--muted); }

        .year-form {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .year-form select {
            font: inherit;
            font-size: .875rem;
            padding: 6px 10px;
            border: 1px solid var(--border);
            border-radius: var(--radius);
            background: var(--surface);
            color: var(--text);
        }

        .year-form select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(25,118,210,.2);
        }

        /* Grades table */
        .group-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f5f5f5;
            border: 1px solid var(--border);
            border-radius: var(--radius) var(--radius) 0 0;
            padding: 10px 16px;
            font-size: .8125rem;
            font-weight: 600;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: .04em;
            margin-top: 20px;
        }

        .group-header:first-child { margin-top: 0; }

        .group-header + .table-card {
            border-top-left-radius: 0;
            border-top-right-radius: 0;
            border-top: none;
        }

        .grade-input {
            width: 100%;
            max-width: 80px;
            font: inherit;
            font-size: .875rem;
            text-align: center;
            font-weight: 600;
            padding: 6px 8px;
            border: 1px solid var(--border);
            border-radius: var(--radius);
            background: var(--surface);
            color: var(--text);
        }

        .grade-input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 2px rgba(25,118,210,.2);
        }

        .status {
            font-size: .75rem;
            font-weight: 600;
            white-space: nowrap;
        }

        .status.passed { color: var(--success); }
        .status.failed { color: var(--danger); }
        .status.inc    { color: var(--primary); }
        .status.ungraded { color: var(--muted); font-style: italic; font-weight: 400; }

        .form-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: 24px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
        }
    </style>
</head>
<body>

    <header class="app-bar">
        <h1>
            <span class="material-icons" aria-hidden="true">grading</span>
            Student Evaluation
        </h1>
        <a href="index.php">
            <span class="material-icons" aria-hidden="true">arrow_back</span>
            Faculty Dashboard
        </a>
    </header>

    <main>

        <form class="toolbar" method="GET">
            <div class="field">
                <label for="curriculum_id">Curriculum</label>
                <select id="curriculum_id" name="curriculum_id" onchange="this.form.submit()">
                    <option value="0">-- Select a Curriculum --</option>
                    <?php foreach ($curriculums as $c): ?>
                        <option value="<?= $c['curriculum_id'] ?>" <?= $selectedCurriculumId == $c['curriculum_id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['curriculum_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php if ($selectedCurriculumId > 0 && !empty($students)): ?>
                <div class="field">
                    <label for="student_id">Student</label>
                    <select id="student_id" name="student_id" onchange="this.form.submit()">
                        <option value="0">-- Select a Student --</option>
                        <?php foreach ($students as $s): ?>
                            <?php
                                $fullName = $s['student_last_name'] . ', ' . $s['student_first_name'];
                                $label    = $s['student_school_id'] . ' - ' . $fullName;
                            ?>
                            <option value="<?= $s['student_id'] ?>" <?= $selectedStudentId == $s['student_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </form>

        <?php if ($selectedCurriculumId === 0): ?>
            <div class="empty-state">
                <span class="material-icons" aria-hidden="true">school</span>
                Select a curriculum to begin evaluating students.
            </div>

        <?php elseif (empty($students)): ?>
            <div class="empty-state">
                <span class="material-icons" aria-hidden="true">group_off</span>
                No students are enrolled in this curriculum yet.
            </div>

        <?php elseif ($selectedStudentId === 0 || !$selectedStudent): ?>
            <div class="empty-state">
                <span class="material-icons" aria-hidden="true">person_search</span>
                Select a student to review and enter grades.
            </div>

        <?php else: ?>

            <!-- Student info + year level update -->
            <div class="card">
                <div class="student-header">
                    <div class="student-id">
                        <span class="name">
                            <?= htmlspecialchars($selectedStudent['student_first_name']) ?>
                            <?= !empty($selectedStudent['student_middle_name']) ? htmlspecialchars($selectedStudent['student_middle_name']) . ' ' : '' ?>
                            <?= htmlspecialchars($selectedStudent['student_last_name']) ?>
                        </span>
                        <span class="meta">
                            <?= htmlspecialchars($selectedStudent['student_school_id']) ?>
                            · <?= htmlspecialchars($selectedStudent['curriculum_name'] ?? 'No curriculum') ?>
                        </span>
                    </div>

                    <form class="year-form" method="POST"
                          action="evaluation.php?action=update_year&curriculum_id=<?= $selectedCurriculumId ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                        <input type="hidden" name="student_id" value="<?= $selectedStudentId ?>">

                        <label for="student_year_level" style="font-size:.8125rem; font-weight:500; color:var(--muted);">
                            Year Level
                        </label>
                        <select id="student_year_level" name="student_year_level">
                            <?php foreach ($yearLevels as $y): ?>
                                <option value="<?= $y ?>" <?= $selectedStudent['student_year_level'] === $y ? 'selected' : '' ?>>
                                    <?= $y ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <button type="submit" class="btn small">
                            <span class="material-icons" aria-hidden="true">save</span>
                            Update
                        </button>
                    </form>
                </div>
            </div>

            <!-- Grade entry -->
            <?php if (empty($groupedSubjects)): ?>
                <div class="empty-state">
                    <span class="material-icons" aria-hidden="true">menu_book</span>
                    No subjects found in this student's curriculum.
                </div>
            <?php else: ?>
                <form method="POST"
                      action="evaluation.php?action=save_grades&curriculum_id=<?= $selectedCurriculumId ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                    <input type="hidden" name="student_id" value="<?= $selectedStudentId ?>">

                    <?php foreach ($groupedSubjects as $groupName => $subjectsList): ?>
                        <div class="group-header">
                            <span><?= htmlspecialchars($groupName) ?></span>
                            <span>
                                <?php
                                    $totalUnits = 0;
                                    foreach ($subjectsList as $s) { $totalUnits += (int) $s['subject_units']; }
                                ?>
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
                                        $statusText = 'Ungraded';
                                        $statusClass = 'ungraded';

                                        if ($grade !== '') {
                                            if (strtoupper((string) $grade) === 'INC') {
                                                $statusText = 'Incomplete'; $statusClass = 'inc';
                                            } elseif ((float) $grade <= 3.00) {
                                                $statusText = 'Passed'; $statusClass = 'passed';
                                            } else {
                                                $statusText = 'Failed'; $statusClass = 'failed';
                                            }
                                        }
                                    ?>
                                        <tr>
                                            <td class="mono"><strong><?= htmlspecialchars($sub['subject_code']) ?></strong></td>
                                            <td><?= htmlspecialchars($sub['subject_title']) ?></td>
                                            <td><?= htmlspecialchars($sub['subject_units']) ?></td>
                                            <td>
                                                <input type="text"
                                                       class="grade-input"
                                                       name="grades[<?= $sub['subject_id'] ?>]"
                                                       value="<?= htmlspecialchars((string) $grade) ?>"
                                                       placeholder="1.0 – 5.0"
                                                       maxlength="4"
                                                       autocomplete="off"
                                                       data-subject-id="<?= $sub['subject_id'] ?>">
                                            </td>
                                            <td class="status <?= $statusClass ?>" id="status-<?= $sub['subject_id'] ?>">
                                                <?= $statusText ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endforeach; ?>

                    <div class="form-actions">
                        <button type="submit" class="btn">
                            <span class="material-icons" aria-hidden="true">save</span>
                            Save Grades
                        </button>
                        <a href="evaluation.php?curriculum_id=<?= $selectedCurriculumId ?>" class="btn secondary">
                            <span class="material-icons" aria-hidden="true">close</span>
                            Clear
                        </a>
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