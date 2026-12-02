<?php $changelog = require APP_ROOT . '/app/changelog.php'; ?>
    <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; padding: 14px 20px; margin-bottom: 20px; background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.07); border-radius: 8px; gap: 16px;">

        <!-- SINISTRA: identita MoonCrater -->
        <a href="index.php" aria-label="MoonCrater dashboard" style="display:flex; align-items:center; gap:16px; text-decoration:none;">
            <img src="assets/img/mooncrater-icon-v2.png" alt="" style="height: 48px; width: 48px; object-fit: contain;">
            <div style="border-left: 1px solid rgba(255,255,255,0.1); padding-left: 16px;">
                <div style="font-size: 18px; font-weight: 700; color: #e5e8e8; letter-spacing: 0.3px; line-height: 1.2;">
                    <?= htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div style="font-size: 11px; color: #7f8c8d; margin-top: 2px; letter-spacing: 0.3px;">
                    <?= htmlspecialchars($appSubtitle, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
        </a>

        <!-- CENTRO: cliente configurabile -->
        <div style="display: flex; align-items: center; gap: 10px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.06); border-radius: 6px; padding: 8px 16px;">
            <img src="<?= htmlspecialchars($customerLogo, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8') ?>" style="display:block;box-sizing:border-box;height:44px;width:clamp(64px,9vw,128px);padding:5px;border-radius:6px;background:#f8fafc;object-fit:contain;">
            <div style="border-left: 1px solid rgba(255,255,255,0.1); padding-left: 10px;">
                <div style="font-size: 10px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px;">Customer</div>
                <div style="font-size: 12px; color: #abb2b9; font-weight: 600;"><?= htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>

        <!-- DESTRA: Versione + User + Logout -->
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">

            <?php
            $btn_style = "display:inline-flex; align-items:center; gap:6px; background:rgba(155,89,182,0.12); border:1px solid rgba(155,89,182,0.4); border-radius:5px; padding:6px 13px; font-size:12px; font-weight:600; font-family:inherit; color:#9b59b6; white-space:nowrap; text-decoration:none; cursor:pointer;";
            ?>

            <button type="button" aria-haspopup="dialog" aria-controls="changelog-modal" onclick="document.getElementById('changelog-modal').showModal()" style="<?= $btn_style ?>">
                📋 v<?= htmlspecialchars($appVersion) ?>
                <?php if (isset($changelog[$appVersion]['date'])): ?>
                    <span style="font-size:10px; opacity:0.65; font-weight:normal;"><?= htmlspecialchars($changelog[$appVersion]['date']) ?></span>
                <?php endif; ?>
            </button>

            <!-- Settings — solo admin -->
            <?php if ($is_admin): ?>
            <a href="settings.php" style="<?= $btn_style ?>">⚙️ Settings</a>
            <?php endif; ?>

            <!-- Utente (non cliccabile) -->
            <span style="<?= $btn_style ?> cursor:default;">
                👤 <strong style="color:#c39bd3;"><?= htmlspecialchars($_SESSION['username']) ?></strong>
            </span>

            <!-- Logout -->
            <form action="logout.php" method="POST" style="margin:0"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>"><button type="submit" style="<?= $btn_style ?>">Logout</button></form>

        </div>
    </div>
<?php require __DIR__ . '/changelog_dialog.php'; ?>
