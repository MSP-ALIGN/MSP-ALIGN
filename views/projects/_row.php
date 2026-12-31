<?php
/**
 * One project's row on Projects (2.54.0, from index.php): drawn with the list, and sent again after a save in the side panel.
 * @var array $it (a roadmap item with client_name, ticket_state and maybe overdue); bool $canEdit, $flat (a sorted list has
 * a Quarter column); string $back (same-site path). Titles, descriptions and client names are escaped.
 */
use Align\Roadmap\Roadmap;

[$catLabel, $catIcon, $catTone] = Roadmap::category($it['category']);
[$stLabel, $stTone] = Roadmap::STATUSES[$it['status']];
[$prLabel, $prTone] = Roadmap::PRIORITIES[$it['priority']];
?>
        <tr class="proj-row<?= $it['status'] === 'declined' ? ' text-muted' : '' ?>" data-row="<?= (int) $it['id'] ?>">
          <td class="card-title-cell">
            <a href="/clients/<?= (int) $it['client_id'] ?>/roadmap<?= $canEdit ? '#modal-roadmap-' . (int) $it['id'] : '' ?>" class="fw-bold" data-panel="/projects/<?= (int) $it['id'] ?>/panel?back=<?= e(rawurlencode($back)) ?>"><?= e($it['title']) ?></a>
            <?php if (!empty($it['overdue'])): ?><span class="badge text-bg-danger ms-1" title="Target quarter has passed">overdue</span><?php endif; ?>
            <?php if ($it['description']): ?><div class="small text-muted proj-desc text-truncate" title="<?= e($it['description']) ?>"><?= e($it['description']) ?></div><?php endif; ?>
          </td>
          <?php if ($flat): ?><td class="small text-nowrap card-cell" data-label="Quarter"><?= $it['target_quarter'] ? e(\Align\Roadmap\Plan::quarterFor($it['target_quarter'])['label'] ?? '') : '<span class="text-muted">—</span>' ?></td><?php endif; ?>
          <td class="small card-cell"><a href="/clients/<?= (int) $it['client_id'] ?>/roadmap"><?= e($it['client_name']) ?></a></td>
          <td class="cell-more"><span class="badge text-bg-<?= e($catTone) ?>"><i class="fas <?= e($catIcon) ?> me-1"></i><?= e($catLabel) ?></span></td>
          <td class="card-cell"><span class="badge text-bg-<?= e($stTone) ?>"><?= e($stLabel) ?></span></td>
          <td class="cell-more"><span class="badge text-bg-<?= e($prTone) ?>"><?= e($prLabel) ?></span></td>
          <td class="text-end text-nowrap card-cell"><?= $it['cost'] !== null ? money((float) $it['cost']) : '<span class="text-muted">—</span>' ?></td>
          <td class="text-end text-nowrap small cell-more"><?= (float) $it['recurring_monthly'] ? money((float) $it['recurring_monthly']) . '/mo' : '' ?></td>
          <?php $ts = $it['ticket_state']; // ticket: link and date; started: when; startable: button; otherwise why not ?>
            <td class="small text-nowrap cell-more<?= $ts['startable'] && $canEdit ? ' card-cell' : '' ?>" data-ticket-state="<?= e($ts['key']) ?>">
              <?php if ($ts['key'] === 'ticket'): $tu = \Align\Providers\Providers::psaLink('ticket', (string) $it['psa_ticket_id']); ?>
                <?= $tu ? '<a href="' . e($tu) . '" target="_blank" rel="noopener">' . e($ts['text']) . '</a>' : e($ts['text']) ?><?= !empty($it['ticket_at']) ? ' <span class="text-muted">· ' . e(fmt_date($it['ticket_at'], 'short')) . '</span>' : '' ?>
              <?php elseif ($ts['key'] === 'started'): // marked started without a ticket; a ticket can follow once one can be made ?>
                <span class="d-block" title="<?= e(\Align\Roadmap\ProjectTickets::startedText($it)) ?>"><i class="fas fa-check text-success me-1"></i><?= e($ts['text']) ?><?php if (!empty($it['ticket_error'])): // a ticket try since then failed or is unclear ?> <i class="fas fa-triangle-exclamation text-danger" title="<?= e('Last ticket try: ' . $it['ticket_error']) ?>" aria-label="<?= e('Last ticket try: ' . $it['ticket_error']) ?>"></i><?php endif; ?></span>
                <?php if ($ts['startable'] && $canEdit): ?><a href="#" class="btn btn-xs btn-outline-primary" data-lazy-modal="/projects/<?= (int) $it['id'] ?>/start?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-start-<?= (int) $it['id'] ?>" aria-label="<?= e('Make the ticket: ' . $it['title'] . ' (' . $it['client_name'] . ')') ?>">Make the ticket</a><?php endif; ?>
              <?php elseif ($ts['startable'] && $canEdit): // due: the solid button; earlier: what it waits for, and the button to start anyway ?>
                <?php if ($ts['key'] !== 'due'): ?><span class="text-muted d-block"><?= e($ts['text']) ?></span><?php endif; ?>
                <a href="#" class="btn btn-xs <?= $ts['key'] === 'due' ? 'btn-primary' : 'btn-outline-primary' ?>" data-lazy-modal="/projects/<?= (int) $it['id'] ?>/start?back=<?= e(rawurlencode($back)) ?>" data-bs-target="#modal-start-<?= (int) $it['id'] ?>" aria-label="<?= e('Ready to start: ' . $it['title'] . ' (' . $it['client_name'] . ')') ?>">Ready to start</a>
              <?php else: ?>
                <span class="text-muted"><?= e($ts['key'] === 'closed' ? '' : $ts['text']) ?></span>
              <?php endif; ?>
            </td>
        </tr>
