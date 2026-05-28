<?php
session_start();
include('config/db.php');

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

if (isset($_POST['soumettre'])) {
    $attempt_id = (int)$_POST['attempt_id'];

    $req = $pdo->prepare("SELECT * FROM attempts WHERE id = ? AND user_id = ? AND statut = 'en_cours'");
    $req->execute([$attempt_id, $user_id]);
    $tentative = $req->fetch();

    if ($tentative) {
        $req_q = $pdo->prepare("SELECT * FROM attempt_questions WHERE attempt_id = ?");
        $req_q->execute([$attempt_id]);
        $aq_list = $req_q->fetchAll();

        $score = 0;

        foreach ($aq_list as $aq) {
            $rep_user = isset($_POST['q_' . $aq['question_id']]) ? (int)$_POST['q_' . $aq['question_id']] : null;

            $req_bonne = $pdo->prepare("SELECT bonne_reponse FROM questions WHERE id = ?");
            $req_bonne->execute([$aq['question_id']]);
            $bonne = (int)$req_bonne->fetchColumn();

            $est_correcte = ($rep_user === $bonne) ? 1 : 0;
            if ($est_correcte) $score++;

            $pdo->prepare("UPDATE attempt_questions SET reponse_utilisateur = ?, est_correcte = ? WHERE id = ?")
                ->execute([$rep_user, $est_correcte, $aq['id']]);
        }

        $score_sur_20 = round($score * 20 / 10, 2);
        $statut = isset($_POST['triche']) && $_POST['triche'] == '1' ? 'invalide' : 'termine';

        $pdo->prepare("UPDATE attempts SET score = ?, score_sur_20 = ?, statut = ?, date_fin = NOW() WHERE id = ?")
            ->execute([$score, $score_sur_20, $statut, $attempt_id]);

        unset($_SESSION['attempt_id']);
        header("Location: resultats.php?id=$attempt_id");
        exit;
    }
}

$tentative_en_cours = null;
if (isset($_SESSION['attempt_id'])) {
    $req = $pdo->prepare("SELECT * FROM attempts WHERE id = ? AND user_id = ? AND statut = 'en_cours'");
    $req->execute([$_SESSION['attempt_id'], $user_id]);
    $tentative_en_cours = $req->fetch();
}

if (!$tentative_en_cours) {
    $questions = $pdo->query("SELECT * FROM questions ORDER BY RAND() LIMIT 10")->fetchAll();

    if (count($questions) < 10) {
        die("<div class='container py-5 text-center'><div class='alert alert-warning'>Pas assez de questions dans la base. Contactez l'administrateur.</div></div>");
    }

    $req = $pdo->prepare("INSERT INTO attempts (user_id, statut, date_debut) VALUES (?, 'en_cours', NOW())");
    $req->execute([$user_id]);
    $attempt_id = $pdo->lastInsertId();

    $_SESSION['attempt_id'] = $attempt_id;

    foreach ($questions as $q) {
        $pdo->prepare("INSERT INTO attempt_questions (attempt_id, question_id) VALUES (?, ?)")
            ->execute([$attempt_id, $q['id']]);
    }

    $_SESSION['attempt_start'] = time();
    header("Location: qcm.php");
    exit;
}

$attempt_id = $tentative_en_cours['id'];

$req_q = $pdo->prepare("
    SELECT q.*
    FROM attempt_questions aq
    JOIN questions q ON aq.question_id = q.id
    WHERE aq.attempt_id = ?
");
$req_q->execute([$attempt_id]);
$questions = $req_q->fetchAll();

$temps_debut   = strtotime($tentative_en_cours['date_debut']);
$temps_restant = max(0, 600 - (time() - $temps_debut));

include('includes/header.php');
?>
<style>
.question-card {
    background: white;
    border-radius: 12px;
    padding: 24px;
    margin-bottom: 20px;
    border: 1px solid #e2e8f0;
}

.question-num {
    color: #2563eb;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 8px;
}

.question-text {
    font-size: 1.05rem;
    font-weight: 600;
    color: #1e293b;
    margin-bottom: 16px;
}

.option-label {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 16px;
    border: 2px solid #e2e8f0;
    border-radius: 8px;
    margin-bottom: 8px;
    cursor: pointer;
    transition: all 0.2s;
    user-select: none;
}

.option-label:hover {
    border-color: #2563eb;
    background: #eff6ff;
}

input[type=radio]:checked + .option-label {
    border-color: #2563eb;
    background: #eff6ff;
}

.timer-bar {
    position: sticky;
    top: 0;
    z-index: 100;
    background: white;
    border-bottom: 1px solid #e2e8f0;
    padding: 12px 0;
}

.timer-display {
    font-size: 1.5rem;
    font-weight: 800;
    color: #1e293b;
}

.timer-danger {
    color: #dc2626 !important;
    animation: pulse 1s infinite;
}

@keyframes pulse {
    0%, 100% { opacity: 1; }
    50%       { opacity: 0.5; }
}

.anticheat-banner {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #991b1b;
    padding: 10px 16px;
    border-radius: 8px;
    margin-bottom: 20px;
    display: none;
}

#fullscreen-overlay {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.97);
    z-index: 9999;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    color: white;
    text-align: center;
    padding: 32px;
}

#fullscreen-overlay h2 {
    font-size: 1.8rem;
    font-weight: 800;
    margin-bottom: 12px;
}

#fullscreen-overlay p {
    color: #94a3b8;
    margin-bottom: 28px;
    max-width: 420px;
}

#btn-fullscreen {
    background: #2563eb;
    color: white;
    border: none;
    padding: 14px 36px;
    border-radius: 10px;
    font-size: 1.1rem;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.2s;
}

#btn-fullscreen:hover {
    background: #1d4ed8;
}
</style>

<!-- ===== OVERLAY PLEIN ÉCRAN ===== -->
<div id="fullscreen-overlay">
    <div style="font-size: 3rem; margin-bottom: 16px;">🖥️</div>
    <h2>Mode examen</h2>
    <p>Ce QCM doit être passé en plein écran. Cliquez sur le bouton ci-dessous pour commencer.</p>
    <button id="btn-fullscreen" onclick="entrerPleinEcran()">
        <i class="bi bi-fullscreen me-2"></i>Commencer en plein écran
    </button>
</div>

<!-- ===== BARRE MINUTEUR ===== -->
<div class="timer-bar">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <span class="fw-semibold text-muted">QCM en cours</span>
            — <?= count($questions) ?> questions · 10 minutes
        </div>
        <div class="d-flex align-items-center gap-2">
            <i class="bi bi-clock text-muted"></i>
            <div class="timer-display" id="timer">10:00</div>
        </div>
    </div>
</div>

<!-- ===== CONTENU DU QCM ===== -->
<div class="container py-4" style="max-width: 800px;">

    <div class="anticheat-banner" id="triche-banner">
        <i class="bi bi-exclamation-triangle me-2"></i>
        <strong>⚠️ Alerte anti-triche :</strong>
        Vous avez quitté la fenêtre d'examen. Cette infraction a été enregistrée.
    </div>

    <form method="POST" id="qcm-form">
        <input type="hidden" name="attempt_id" value="<?= $attempt_id ?>">
        <input type="hidden" name="triche" id="triche-flag" value="0">

        <?php foreach ($questions as $i => $q): ?>
        <div class="question-card">
            <div class="question-num">Question <?= $i + 1 ?> / <?= count($questions) ?></div>
            <div class="question-text"><?= htmlspecialchars($q['question']) ?></div>

            <?php for ($r = 1; $r <= 4; $r++): ?>
            <div>
                <input type="radio"
                       name="q_<?= $q['id'] ?>"
                       value="<?= $r ?>"
                       id="q<?= $q['id'] ?>r<?= $r ?>"
                       style="display:none;">
                <label for="q<?= $q['id'] ?>r<?= $r ?>" class="option-label">
                    <span style="width:28px; height:28px; border-radius:50%; background:#e2e8f0;
                                 display:flex; align-items:center; justify-content:center;
                                 font-size:13px; font-weight:700; flex-shrink:0;">
                        <?= ['A','B','C','D'][$r-1] ?>
                    </span>
                    <?= htmlspecialchars($q['reponse'.$r]) ?>
                </label>
            </div>
            <?php endfor; ?>
        </div>
        <?php endforeach; ?>

        <div class="card p-4 text-center">
            <p class="text-muted mb-3">
                Vérifiez bien vos réponses avant de soumettre.
                <strong>Vous ne pourrez pas revenir en arrière.</strong>
            </p>
            <button type="submit" name="soumettre" class="btn btn-primary btn-lg px-5 fw-bold">
                <i class="bi bi-send me-2"></i>Soumettre mes réponses
            </button>
        </div>
    </form>
</div>

<!-- ===== JAVASCRIPT ===== -->
<script>
let secondes = <?= $temps_restant ?>;
let triched = false;

function updateTimer() {
    const minutes = Math.floor(secondes / 60);
    const secs    = secondes % 60;
    const el      = document.getElementById('timer');

    el.textContent = String(minutes).padStart(2, '0') + ':' + String(secs).padStart(2, '0');

    if (secondes <= 60) {
        el.classList.add('timer-danger');
    }

    if (secondes <= 0) {
        document.getElementById('triche-flag').value = triched ? '1' : '0';
        document.getElementById('qcm-form').submit();
        return;
    }

    secondes--;
}

updateTimer();
setInterval(updateTimer, 1000);

document.addEventListener('visibilitychange', function() {
    if (document.hidden) {
        triched = true;
        document.getElementById('triche-flag').value = '1';
        document.getElementById('triche-banner').style.display = 'block';
    }
});

document.addEventListener('contextmenu', function(e) { e.preventDefault(); });
document.addEventListener('copy',  function(e) { e.preventDefault(); });
document.addEventListener('paste', function(e) { e.preventDefault(); });

// ===== PLEIN ÉCRAN =====
let fullscreenActif = false; // true seulement après que l'étudiant a cliqué sur le bouton

function entrerPleinEcran() {
    const el = document.documentElement;
    const req = el.requestFullscreen || el.webkitRequestFullscreen || el.mozRequestFullScreen || el.msRequestFullscreen;
    if (req) {
        req.call(el).then(() => {
            fullscreenActif = true;
            document.getElementById('fullscreen-overlay').style.display = 'none';
        }).catch(() => {
            fullscreenActif = true;
            document.getElementById('fullscreen-overlay').style.display = 'none';
        });
    } else {
        fullscreenActif = true;
        document.getElementById('fullscreen-overlay').style.display = 'none';
    }
}

function gererSortieFullscreen() {
    const estEnPleinEcran = document.fullscreenElement || document.webkitFullscreenElement;
    // Ne rien faire si l'étudiant n'a pas encore activé le plein écran
    if (!fullscreenActif) return;
    if (!estEnPleinEcran) {
        fullscreenActif = false;
        triched = true;
        document.getElementById('triche-flag').value = '1';
        document.getElementById('triche-banner').innerHTML =
            '<i class="bi bi-exclamation-triangle me-2"></i>' +
            '<strong>⚠️ Alerte anti-triche :</strong> ' +
            'Vous avez quitté le mode plein écran. Cette infraction a été enregistrée.';
        document.getElementById('triche-banner').style.display = 'block';

        const overlay = document.getElementById('fullscreen-overlay');
        overlay.querySelector('h2').textContent = '⚠️ Retournez en plein écran';
        overlay.querySelector('p').textContent = 'Vous avez quitté le plein écran. Cette infraction est enregistrée. Revenez en plein écran pour continuer.';
        overlay.style.display = 'flex';
    }
}

document.addEventListener('fullscreenchange', gererSortieFullscreen);
document.addEventListener('webkitfullscreenchange', gererSortieFullscreen);
</script>

<?php include('includes/footer.php'); ?>