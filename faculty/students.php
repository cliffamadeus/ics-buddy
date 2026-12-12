<?php
require '../config/config.php'; 
requireRole('faculty');
requireCsrfToken();

$action = $_GET['action'] ?? '';

// 1. Get the actual Faculty ID
$facultyId = (int) ($_SESSION['faculty_id'] ?? 0);
if ($facultyId <= 0 && isset($_SESSION['user_id'])) {
    $stmt = $pdo->prepare("SELECT faculty_id FROM users WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $facultyId = (int) $stmt->fetchColumn();
}

//-----------------------------------------------------------
// Handle Bookmark Toggle
//-----------------------------------------------------------
if ($action === 'toggle_bookmark') {
    $studentId = (int) ($_GET['student_id'] ?? 0);

    if ($studentId > 0 && $facultyId > 0) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM faculty_student_bookmarks WHERE student_id = ?");
            $stmt->execute([$studentId]);
            $existing = $stmt->fetch();

            if ($existing) {
                if ((int)$existing['faculty_id'] === $facultyId) {
                    $stmt = $pdo->prepare("DELETE FROM faculty_student_bookmarks WHERE student_id = ? AND faculty_id = ?");
                    $stmt->execute([$studentId, $facultyId]);
                    $_SESSION['alert'] = 'Bookmark removed.';
                } else {
                    $_SESSION['alert'] = 'This student is already bookmarked by another faculty member.';
                }
            } else {
                $stmt = $pdo->prepare("INSERT INTO faculty_student_bookmarks (student_id, faculty_id) VALUES (?, ?)");
                $stmt->execute([$studentId, $facultyId]);
                $_SESSION['alert'] = 'Student bookmarked. You can now evaluate them.';
            }
        } catch (PDOException $e) {
            $_SESSION['alert'] = 'Database error: ' . $e->getMessage();
        }
    } else {
        $_SESSION['alert'] = 'Invalid request.';
    }

    $redirectTab = $_GET['tab'] ?? 'all';
    header('Location: students.php?tab=' . $redirectTab);
    exit;
}

//-----------------------------------------------------------
// Fetch Filters & Students
//-----------------------------------------------------------
$tab          = $_GET['tab'] ?? 'all'; 
$filterCourse = trim($_GET['filter_course'] ?? '');
$filterYear   = trim($_GET['filter_year'] ?? '');
$filterStatus = trim($_GET['filter_status'] ?? '');
$search       = trim($_GET['search'] ?? '');

$sql = "
    SELECT s.*, 
           b.faculty_id AS bookmarked_by,
           f.faculty_first_name, f.faculty_last_name
    FROM students s
    LEFT JOIN faculty_student_bookmarks b ON s.student_id = b.student_id
    LEFT JOIN faculty f ON b.faculty_id = f.faculty_id
    WHERE 1=1
";
$params = [];

if ($tab === 'bookmarked') {
    $sql .= " AND b.faculty_id = ?";
    $params[] = $facultyId;
}

if ($filterCourse !== '') {
    $sql .= " AND s.student_course = ?";
    $params[] = $filterCourse;
}
if ($filterYear !== '') {
    $sql .= " AND s.student_year_level = ?";
    $params[] = $filterYear;
}
if ($filterStatus !== '') {
    $sql .= " AND s.student_status = ?";
    $params[] = $filterStatus;
}
if ($search !== '') {
    $sql .= " AND (s.student_school_id LIKE ? OR s.student_first_name LIKE ? OR s.student_last_name LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
$sql .= " ORDER BY s.student_id DESC";

$students = [];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $students = $stmt->fetchAll();
} catch (PDOException $e) {
    $_SESSION['alert'] = 'Database Query Error: ' . $e->getMessage();
}

$hasFilters = $filterCourse !== '' || $filterYear !== '' || $filterStatus !== '' || $search !== '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Directory</title>
    <link rel="stylesheet" href="https://fonts.googleapis.com/icon?family=Material+Icons">
    <style>
        :root {
            --bg: #f5f5f5;
            --surface: #ffffff;
            --text: #212121;
            --muted: #757575;
            --primary: #1976d2;
            --warning: #ed6c02;
            --border: #e0e0e0;
            --shadow: 0 1px 3px rgba(0,0,0,.12), 0 1px 2px rgba(0,0,0,.08);
            --radius: 8px;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
        .app-bar { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 20px; background: var(--surface); box-shadow: var(--shadow); position: sticky; top: 0; z-index: 10; }
        .app-bar h1 { font-size: 1.125rem; font-weight: 500; margin: 0; display: flex; align-items: center; gap: 10px; }
        .app-bar a { display: inline-flex; align-items: center; gap: 6px; color: var(--primary); text-decoration: none; font-size: .875rem; }
        .app-bar a:hover { text-decoration: underline; }
        .app-bar .material-icons { font-size: 20px; }
        main { max-width: 1100px; margin: 0 auto; padding: 24px 20px 48px; }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid var(--border); margin-bottom: 20px; }
        .tabs a { display: inline-flex; align-items: center; gap: 6px; padding: 10px 16px; font-size: .875rem; font-weight: 500; color: var(--muted); text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; border-radius: var(--radius) var(--radius) 0 0; }
        .tabs a:hover { color: var(--text); background: #fafafa; }
        .tabs a.active { color: var(--primary); border-bottom-color: var(--primary); }
        .tabs a .material-icons { font-size: 18px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; font: inherit; font-size: .875rem; cursor: pointer; border: none; border-radius: var(--radius); padding: 8px 16px; background: var(--primary); color: #fff; text-decoration: none; transition: opacity .15s ease; }
        .btn:hover { opacity: .9; }
        .btn.secondary { background: var(--surface); color: var(--text); border: 1px solid var(--border); box-shadow: var(--shadow); }
        .btn.small { padding: 5px 10px; font-size: .8125rem; }
        .btn .material-icons { font-size: 18px; }
        .filters { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); padding: 16px; margin-bottom: 20px; }
        .filters .field { display: flex; flex-direction: column; gap: 6px; min-width: 160px; }
        .filters .field.search { flex: 1 1 220px; }
        .filters label { font-size: .8125rem; font-weight: 500; color: var(--muted); }
        .filters input, .filters select { font: inherit; font-size: .875rem; padding: 8px 12px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
        .filters input:focus, .filters select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 2px rgba(25,118,210,.2); }
        .filters .filter-actions { display: flex; gap: 8px; }
        .filters .clear { display: inline-flex; align-items: center; gap: 4px; font-size: .875rem; color: var(--muted); text-decoration: none; padding: 8px; border-radius: var(--radius); }
        .filters .clear:hover { background: var(--bg); }
        .results-count { font-size: .875rem; color: var(--muted); margin: 0 0 12px; }
        .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: .875rem; }
        thead th { text-align: left; padding: 12px 16px; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--border); white-space: nowrap; background: #fafafa; }
        tbody td { padding: 12px 16px; border-bottom: 1px solid var(--border); vertical-align: middle; }
        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #fafafa; }
        .empty { padding: 32px 16px; text-align: center; color: var(--muted); }
        .bookmark-btn { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border: none; background: transparent; border-radius: 50%; cursor: pointer; color: var(--muted); text-decoration: none; transition: background .15s ease, color .15s ease; }
        .bookmark-btn:hover { background: #f0f0f0; color: var(--primary); }
        .bookmark-btn.active { color: var(--warning); }
        .bookmark-btn.active:hover { color: #c25e00; }
        .taken-badge { display: inline-flex; align-items: center; gap: 4px; font-size: .6875rem; font-weight: 600; color: var(--muted); background: var(--bg); padding: 4px 8px; border-radius: 999px; white-space: nowrap; }
    </style>
</head>
<body>
    <header class="app-bar">
        <h1><span class="material-icons">school</span> Student Directory</h1>
        <a href="index.php"><span class="material-icons">arrow_back</span> Faculty Dashboard</a>
    </header>

    <main>
        <nav class="tabs">
            <a href="students.php?tab=all" class="<?= $tab === 'all' ? 'active' : '' ?>">
                <span class="material-icons">group</span> All Students
            </a>
            <a href="students.php?tab=bookmarked" class="<?= $tab === 'bookmarked' ? 'active' : '' ?>">
                <span class="material-icons">bookmarks</span> My Bookmarks
            </a>
        </nav>

        <form class="filters" method="GET">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
            <div class="field search">
                <label for="search">Search</label>
                <input type="text" id="search" name="search" placeholder="School ID or name" value="<?= htmlspecialchars($search) ?>">
            </div>
            <div class="field">
                <label for="filter_course">Course</label>
                <select id="filter_course" name="filter_course">
                    <option value="">All</option>
                    <?php foreach (['BSIT','BSA-AGRONOMY','BSEE','BSCE','BSME','BSED'] as $c): ?>
                        <option value="<?= $c ?>" <?= $filterCourse === $c ? 'selected' : '' ?>><?= $c ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="filter_year">Year Level</label>
                <select id="filter_year" name="filter_year">
                    <option value="">All</option>
                    <?php for ($y = 1; $y <= 5; $y++): ?>
                        <option value="<?= $y ?>" <?= $filterYear === (string)$y ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="field">
                <label for="filter_status">Status</label>
                <select id="filter_status" name="filter_status">
                    <option value="">All</option>
                    <?php foreach (['regular','irregular','active','inactive','graduated','dropped'] as $s): ?>
                        <option value="<?= $s ?>" <?= $filterStatus === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-actions">
                <button type="submit" class="btn">
                    <span class="material-icons">filter_list</span> Filter
                </button>
                <?php if ($hasFilters): ?>
                    <a class="clear" href="students.php?tab=<?= htmlspecialchars($tab) ?>">
                        <span class="material-icons">close</span> Clear
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <p class="results-count"><?= count($students) ?> student<?= count($students) === 1 ? '' : 's' ?> found</p>

        <div class="card">
            <table>
                <thead>
                    <tr>
                        <th>School ID</th>
                        <th>Name</th>
                        <th>Course</th>
                        <th>Year Level</th>
                        <th>Status</th>
                        <th>Evaluation</th>
                        <th style="text-align: right;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="7" class="empty">No students match your filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($students as $student): 
                            $isMyBookmark = ((int)$student['bookmarked_by'] === $facultyId);
                            $isOtherBookmark = (!empty($student['bookmarked_by']) && !$isMyBookmark);
                        ?>
                            <tr>
                                <td><?= htmlspecialchars($student['student_school_id']) ?></td>
                                <td>
                                    <?= htmlspecialchars($student['student_first_name']) ?> 
                                    <?= !empty($student['student_middle_name']) ? htmlspecialchars($student['student_middle_name']) . ' ' : '' ?>
                                    <?= htmlspecialchars($student['student_last_name']) ?>
                                </td>
                                <td><?= htmlspecialchars($student['student_course']) ?></td>
                                <td><?= htmlspecialchars($student['student_year_level']) ?></td>
                                <td><?= htmlspecialchars(ucfirst($student['student_status'])) ?></td>
                                <td>
                                    <?php if ($isOtherBookmark): ?>
                                        <span class="taken-badge" title="Evaluated by <?= htmlspecialchars($student['faculty_first_name'] . ' ' . $student['faculty_last_name']) ?>">
                                            <span class="material-icons" style="font-size:14px;">lock</span> Taken
                                        </span>
                                    <?php elseif ($isMyBookmark): ?>
                                        <a href="students.php?action=toggle_bookmark&student_id=<?= $student['student_id'] ?>&tab=<?= htmlspecialchars($tab) ?>" class="bookmark-btn active" title="Remove bookmark">
                                            <span class="material-icons">bookmark</span>
                                        </a>
                                    <?php else: ?>
                                        <a href="students.php?action=toggle_bookmark&student_id=<?= $student['student_id'] ?>&tab=<?= htmlspecialchars($tab) ?>" class="bookmark-btn" title="Bookmark for evaluation">
                                            <span class="material-icons">bookmark_border</span>
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <?php if ($isOtherBookmark): ?>
                                        <span class="btn secondary small" style="opacity: 0.5; cursor: not-allowed;">
                                            <span class="material-icons">lock</span> Locked
                                        </span>
                                    <?php elseif ($isMyBookmark): ?>
                                        <!-- Send them to evaluation.php and attach the student ID -->
                                        <a href="evaluation.php?student_id=<?= $student['student_id'] ?>" class="btn small">
                                            <span class="material-icons">edit_document</span> Evaluate
                                        </a>
                                    <?php else: ?>
                                        <a href="students.php?action=toggle_bookmark&student_id=<?= $student['student_id'] ?>&tab=<?= htmlspecialchars($tab) ?>" class="btn secondary small">
                                            <span class="material-icons">bookmark_add</span> Bookmark
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (isset($_SESSION['alert'])): ?>
            <script>alert(<?= json_encode($_SESSION['alert']) ?>);</script>
            <?php unset($_SESSION['alert']); ?>
        <?php endif; ?>
    </main>
</body>
</html>