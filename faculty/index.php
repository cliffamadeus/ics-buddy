<?php
require '../config/config.php';

requireRole('faculty');
requireCsrfToken();

$section = $_GET['section'] ?? 'dashboard';

//-----------------------------------------------------------
// Password Reset Request
//-----------------------------------------------------------

if (($_GET['action'] ?? '') === 'request_reset') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $userId = $_SESSION['user_id'] ?? null;

        if ($userId) {

            $stmt = $pdo->prepare("
                SELECT reset_request_id
                FROM password_reset_requests
                WHERE user_id = ?
                    AND reset_request_status = 'pending'
                LIMIT 1
            ");

            $stmt->execute([$userId]);

            if ($stmt->fetch()) {
                $_SESSION['alert'] =
                    'You already have a pending password reset request. '
                    . 'Please wait for an administrator to handle it.';
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO password_reset_requests (
                        user_id,
                        reset_request_status
                    )
                    VALUES (?, 'pending')
                ");
                $stmt->execute([$userId]);

                logActivity(
                    $pdo,
                    $userId,
                    $_SESSION['user_email'] ?? null,
                    'request-password-reset',
                    'success'
                );

                $_SESSION['alert'] =
                    'Your password reset request has been submitted. '
                    . 'Please wait for an administrator to reset your password.';
            }
        }

        header("Location: index.php?section=reset");
        exit;
    }
}

//-----------------------------------------------------------
// Fetch user's own reset request history
//-----------------------------------------------------------

$myResetRequests = [];

if (isset($_SESSION['user_id'])) {

    $stmt = $pdo->prepare("
        SELECT
            reset_request_id,
            reset_request_status,
            reset_request_created_at,
            reset_request_resolved_at
        FROM password_reset_requests
        WHERE user_id = ?
        ORDER BY reset_request_id DESC
        LIMIT 10
    ");

    $stmt->execute([$_SESSION['user_id']]);

    $myResetRequests = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Faculty Dashboard</title>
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
            --warning: #ed6c02;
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

        .app-bar form { margin: 0; }
        .app-bar .material-icons { font-size: 20px; }

        main {
            max-width: 960px;
            margin: 0 auto;
            padding: 24px 20px 48px;
        }

        /* Dashboard grid cards */
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .card {
            display: block;
            background: var(--surface);
            border: 1px solid var(--border);
             
            padding: 20px;
            text-decoration: none;
            color: inherit;
            box-shadow: var(--shadow);
            transition: transform .15s ease, box-shadow .15s ease;
        }

        .card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 10px rgba(0,0,0,.12);
        }

        .card:focus-visible {
            outline: 2px solid var(--primary);
            outline-offset: 2px;
        }

        .card .material-icons {
            font-size: 28px;
            color: var(--primary);
            margin-bottom: 12px;
        }

        .card h2 {
            font-size: 1rem;
            font-weight: 500;
            margin: 0 0 4px;
        }

        .card p {
            font-size: .875rem;
            color: var(--muted);
            margin: 0;
        }

        /* Inner forms and tables for Reset Password */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font: inherit;
            font-size: .875rem;
            cursor: pointer;
            border: none;
             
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

        .panel {
            background: var(--surface);
            border: 1px solid var(--border);
             
            box-shadow: var(--shadow);
            padding: 24px;
            margin-bottom: 24px;
        }

        .panel h2 {
            font-size: 1.125rem;
            font-weight: 500;
            margin: 0 0 12px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .panel h2 .material-icons { font-size: 22px; color: var(--primary); }
        .panel p { margin: 0 0 16px; font-size: .875rem; }
        .panel p.muted { color: var(--muted); }

        .banner {
            display: flex;
            align-items: flex-start;
            gap: 10px;
             
            padding: 12px 16px;
            font-size: .875rem;
            margin-bottom: 16px;
        }

        .banner.warning { background: #fff8e1; border: 1px solid #ffe082; color: #6d4c00; }
        .banner.warning .material-icons { font-size: 20px; flex-shrink: 0; }

        .table-card {
            background: var(--surface);
            border: 1px solid var(--border);
             
            box-shadow: var(--shadow);
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: .8125rem;
        }

        thead th {
            text-align: left;
            padding: 12px 16px;
            font-weight: 500;
            color: var(--muted);
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
            background: #fafafa;
        }

        tbody td {
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }

        tbody tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #fafafa; }

        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .75rem; }
        .nowrap { white-space: nowrap; }

        .badge {
            display: inline-block;
            font-size: .6875rem;
            font-weight: 600;
            padding: 2px 8px;
             
            text-transform: capitalize;
            white-space: nowrap;
        }

        .badge.success { background: #e8f5e9; color: var(--success); }
        .badge.warning { background: #fff3e0; color: var(--warning); }

        .empty-row td {
            text-align: center;
            padding: 32px 16px;
            color: var(--muted);
        }

        .section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 16px;
        }

        .section-header h1 {
            font-size: 1.25rem;
            font-weight: 500;
            margin: 0;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--primary);
            text-decoration: none;
            font-size: .875rem;
        }

        .back-link:hover { text-decoration: underline; }
    </style>
</head>
<body>

    <header class="app-bar">
        <h1>
            <span class="material-icons" aria-hidden="true">school</span>
            Faculty Dashboard
        </h1>
        <form method="POST" action="../auth/signout.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
            <button type="submit" class="btn">
                <span class="material-icons" aria-hidden="true">logout</span>
                Sign Out
            </button>
        </form>
    </header>

    <main>
        <?php if ($section === 'dashboard'): ?>

            <div class="grid">
                <a class="card" href="students.php">
                    <span class="material-icons" aria-hidden="true">science-outline</span>
                    <h2>Student Evaluation</h2>
                    <p>Review student profiles, update year levels, and input course grades.</p>
                </a>
                <a class="card" href="index.php?section=reset">
                    <span class="material-icons" aria-hidden="true">lock_reset</span>
                    <h2>Password Reset</h2>
                    <p>Request a password reset if you have forgotten your credentials.</p>
                </a>
            </div>

        <?php elseif ($section === 'reset'): ?>

            <div class="section-header">
                <h1>Password Reset</h1>
                <a href="index.php" class="back-link">
                    <span class="material-icons" style="font-size:18px;">arrow_back</span>
                    Back to Dashboard
                </a>
            </div>

            <div class="panel">
                <h2>
                    <span class="material-icons" aria-hidden="true">lock_reset</span>
                    Submit Request
                </h2>

                <p class="muted">
                    If you've forgotten your password or would like it reset, submit a request below.
                    An administrator will reset it for you.
                </p>

                <?php
                $hasPending = false;
                foreach ($myResetRequests as $r) {
                    if ($r['reset_request_status'] === 'pending') { $hasPending = true; break; }
                }
                ?>

                <?php if ($hasPending): ?>
                    <div class="banner warning" style="margin-bottom: 0;">
                        <span class="material-icons" aria-hidden="true">pending</span>
                        <div>You already have a pending password reset request.</div>
                    </div>
                <?php else: ?>
                    <form method="POST" action="index.php?section=reset&action=request_reset" style="margin-top: 16px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                        <button type="submit" class="btn">
                            <span class="material-icons" aria-hidden="true">send</span>
                            Request Password Reset
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="panel">
                <h2>
                    <span class="material-icons" aria-hidden="true">history</span>
                    Recent Requests
                </h2>

                <div class="table-card">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Status</th>
                                <th>Requested At</th>
                                <th>Resolved At</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($myResetRequests)): ?>
                                <tr class="empty-row">
                                    <td colspan="4">No reset requests yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($myResetRequests as $r): ?>
                                    <tr>
                                        <td class="mono"><?= htmlspecialchars($r['reset_request_id']) ?></td>
                                        <td>
                                            <?php if ($r['reset_request_status'] === 'pending'): ?>
                                                <span class="badge warning">Pending</span>
                                            <?php else: ?>
                                                <span class="badge success">Done</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="nowrap"><?= htmlspecialchars($r['reset_request_created_at']) ?></td>
                                        <td class="nowrap">
                                            <?= $r['reset_request_resolved_at']
                                                ? htmlspecialchars($r['reset_request_resolved_at'])
                                                : '—' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php endif; ?>

        <?php if (isset($_SESSION['alert'])): ?>
            <script>alert(<?= json_encode($_SESSION['alert']) ?>);</script>
            <?php unset($_SESSION['alert']); ?>
        <?php endif; ?>
    </main>
</body>
</html>