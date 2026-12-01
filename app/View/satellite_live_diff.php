    <section class="card" id="live-satellite-diff" aria-labelledby="live-satellite-diff-title">
        <h2 id="live-satellite-diff-title">Live Satellite Diff</h2>
        <form method="post" action="<?= htmlspecialchars($diffPageUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <button type="submit" class="btn-header" name="action" value="compare">Compare with Satellite</button>
        </form>
        <?php if ($diffNotice !== ''): ?><p role="status"><?= htmlspecialchars($diffNotice) ?></p><?php endif; ?>
        <?php if ($diffError !== ''): ?><p role="alert"><?= htmlspecialchars($diffError) ?></p><?php endif; ?>
        <?php if ($diffComparison): ?>
            <div class="live-diff-dates">
                <span>Last comparison <strong><?= htmlspecialchars($diffFormatDate($diffComparison['at'])) ?></strong></span>
                <span>Current CSV snapshot <strong><?= $diffComparison['import'] ? htmlspecialchars($diffFormatDate($diffComparison['import']['imported_at'])) : 'No CSV imported' ?></strong></span>
                <span>Satellite <strong><?= count($diffGroups['satellite']) + count($diffGroups['both']) ?></strong></span>
                <span>MoonCrater <strong><?= count($diffGroups['mooncrater']) + count($diffGroups['both']) ?></strong></span>
            </div>
            <nav class="live-diff-tabs" aria-label="Satellite comparison results">
                <a class="btn-header" href="<?= htmlspecialchars($diffUrl()) ?>" <?= $diffView === '' ? 'aria-current="page"' : '' ?>>Differences</a>
                <?php foreach ($diffLabels as $key => $label): ?>
                    <a class="btn-header" href="<?= htmlspecialchars($diffUrl($key)) ?>" <?= $diffView === $key ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?> · <?= count($diffGroups[$key]) ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if (!empty($diffVisible['mooncrater'])): ?><div><a class="btn-header" href="satellite_cleaning.php">Open Satellite Server Cleaning</a></div><?php endif; ?>
            <form method="post" action="<?= htmlspecialchars($diffPageUrl) ?>" class="live-diff-table-form" onsubmit="return confirm('Add the selected hosts to the MoonCrater inventory?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <?php if ($diffCanSync): ?><div><button type="submit" class="btn-header" name="action" value="sync">Sync selected to MoonCrater</button></div><?php endif; ?>
                <div class="table-wrapper">
                    <table class="table">
                        <thead><tr><?php if ($diffCanSync): ?><th scope="col">Select</th><?php endif; ?><th scope="col">Hostname</th><th scope="col">Presence</th><th scope="col">MoonCrater Role</th><th scope="col">MoonCrater Status</th><th scope="col">Possible Aliases</th></tr></thead>
                        <tbody>
                        <?php foreach ($diffVisible as $key => $rows): ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <?php if ($diffCanSync): ?><td><?php if ($key === 'satellite' && satellite_diff_can_sync($row)): ?><input type="checkbox" name="hosts[]" value="<?= htmlspecialchars($row['hostname']) ?>" aria-label="Select <?= htmlspecialchars($row['hostname']) ?>"><?php endif; ?></td><?php endif; ?>
                                    <td><?= htmlspecialchars($row['hostname']) ?></td>
                                    <td><?= htmlspecialchars($diffLabels[$key]) ?></td>
                                    <td><?= htmlspecialchars($row['role'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($row['status'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($row['aliases'] ? implode(', ', $row['aliases']) : '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        <?php if (!array_filter($diffVisible)): ?><tr><td colspan="<?= $diffCanSync ? 6 : 5 ?>"><?= $diffView === '' ? 'No differences found.' : 'No hosts in this view.' ?></td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        <?php else: ?>
            <p>Run a live comparison by hostname and review possible aliases before syncing hosts.</p>
        <?php endif; ?>
    </section>
