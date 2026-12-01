<dialog id="changelog-modal" aria-labelledby="changelog-title" style="box-sizing:border-box;background:#1a1a2e;border:1px solid rgba(155,89,182,.3);border-radius:10px;width:min(700px, calc(100% - 32px));max-height:80vh;padding:28px;">
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
        <div>
            <div id="changelog-title" style="font-size: 16px; font-weight: 700; color: #e5e8e8;">📋 Changelog</div>
            <div style="font-size: 11px; color: #7f8c8d; margin-top: 2px;">MoonCrater — Infrastructure Control Plane Patching</div>
        </div>
        <form method="dialog">
            <button type="submit" class="btn-header">✕ Close</button>
        </form>
    </div>

    <?php foreach ($changelog as $ver => $entry): ?>
    <?php if (!$entry['changes']) continue; ?>
    <div style="margin-bottom: 24px; padding-bottom: 24px; border-bottom: 1px solid rgba(255,255,255,0.06);">
        <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 12px;">
            <span style="background: <?= $ver === $appVersion ? 'rgba(155,89,182,0.2)' : 'rgba(255,255,255,0.05)' ?>; border: 1px solid <?= $ver === $appVersion ? 'rgba(155,89,182,0.5)' : 'rgba(255,255,255,0.1)' ?>; color: <?= $ver === $appVersion ? '#9b59b6' : '#7f8c8d' ?>; border-radius: 4px; padding: 3px 10px; font-size: 13px; font-weight: bold;">
                <?= $ver === 'Unreleased' ? 'Unreleased' : 'v' . htmlspecialchars((string) $ver) ?>
            </span>
            <?php if (!empty($entry['date'])): ?>
                <span style="font-size: 12px; color: #566573;"><?= htmlspecialchars($entry['date']) ?></span>
            <?php endif; ?>
            <?php if ($ver === $appVersion): ?>
            <span style="background: rgba(46,204,113,0.15); color: #2ecc71; border: 1px solid rgba(46,204,113,0.3); border-radius: 3px; padding: 1px 7px; font-size: 10px; font-weight: bold;">CURRENT</span>
            <?php endif; ?>
        </div>
        <ul style="margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 5px;">
            <?php foreach ($entry['changes'] as $change): ?>
            <li style="font-size: 12px; color: #abb2b9; line-height: 1.5;"><?= htmlspecialchars($change) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endforeach; ?>
</dialog>
