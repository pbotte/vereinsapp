<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function effective_group_join_link(array $invitation): ?string
{
    $groupLink = trim((string) ($invitation['group_whatsapp_join_url'] ?? ''));
    return $groupLink === '' ? null : $groupLink;
}

$pdo = db();
$user = current_user();
$errors = [];
$success = null;
$duplicate = null;
$newCredentials = null;
$postRegistrationGroupLink = null;
$registrationCreated = false;
$registrationSummary = null;

$token = trim((string) ($_GET['t'] ?? $_POST['token'] ?? ''));
$invitation = null;

if ($token !== '') {
    $stmt = $pdo->prepare(
        'SELECT i.*, g.name AS group_name, g.description AS group_description, g.whatsapp_join_url AS group_whatsapp_join_url
         FROM invitations i
         INNER JOIN training_groups g ON g.id = i.group_id
         WHERE i.token = :token
         LIMIT 1'
    );
    $stmt->execute(['token' => $token]);
    $invitation = $stmt->fetch();
}

$isExpired = false;
if ($invitation) {
    $isExpired = strtotime((string) $invitation['expires_at']) < time();
}

if (request_is_post()) {
    verify_csrf_or_fail();

    try {
        if (!$invitation) {
            throw new RuntimeException('Einladung nicht gefunden.');
        }
        if ($isExpired) {
            throw new RuntimeException('Einladung ist abgelaufen.');
        }

        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'join_logged_in') {
            if (!$user || $user['role'] !== 'sportler') {
                throw new RuntimeException('Nur angemeldete Sportler können direkt beitreten.');
            }

            $attached = attach_athlete_to_group($pdo, (int) $user['id'], (int) $invitation['group_id']);
            $pdo->prepare('UPDATE invitations SET usage_count = usage_count + 1 WHERE id = :id')->execute(['id' => $invitation['id']]);
            audit_log('create', 'athlete_group_membership', (int) $user['id'], ['group_id' => $invitation['group_id'], 'source' => 'invitation_logged_in']);

            $success = $attached
                ? 'Du wurdest der Gruppe hinzugefügt.'
                : 'Du bist bereits in dieser Gruppe aktiv.';
            $inviteGroupLink = effective_group_join_link($invitation);
            if ($inviteGroupLink !== null) {
                $postRegistrationGroupLink = $inviteGroupLink;
            }
        }

        if ($action === 'use_existing') {
            $existingAthleteId = (int) ($_POST['existing_athlete_id'] ?? 0);
            if ($existingAthleteId < 1) {
                throw new RuntimeException('Bestehender Sportler fehlt.');
            }

            $attached = attach_athlete_to_group($pdo, $existingAthleteId, (int) $invitation['group_id']);
            $pdo->prepare('UPDATE invitations SET usage_count = usage_count + 1 WHERE id = :id')->execute(['id' => $invitation['id']]);
            audit_log('create', 'athlete_group_membership', $existingAthleteId, ['group_id' => $invitation['group_id'], 'source' => 'invitation_existing']);

            $success = $attached
                ? 'Bestehender Sportler wurde der Gruppe zugeordnet.'
                : 'Sportler war bereits in der Gruppe aktiv.';
            $inviteGroupLink = effective_group_join_link($invitation);
            if ($inviteGroupLink !== null) {
                $postRegistrationGroupLink = $inviteGroupLink;
            }
        }

        if ($action === 'create_new') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $birthdate = trim((string) ($_POST['birthdate'] ?? ''));

            if ($firstName === '' || $lastName === '' || $birthdate === '') {
                throw new RuntimeException('Vorname, Nachname und Geburtsdatum sind Pflicht.');
            }

            $dupStmt = $pdo->prepare(
                'SELECT * FROM athletes
                 WHERE LOWER(first_name) = :first_name
                   AND LOWER(last_name) = :last_name
                   AND birthdate = :birthdate
                 LIMIT 1'
            );
            $dupStmt->execute([
                'first_name' => normalize_name($firstName),
                'last_name' => normalize_name($lastName),
                'birthdate' => $birthdate,
            ]);
            $found = $dupStmt->fetch();

            if ($found) {
                $duplicate = $found;
                set_flash('error', 'Sportler bereits angelegt, soll er verwendet werden?');
            } else {
                $initialPassword = birthdate_password($birthdate);

                $insert = $pdo->prepare(
                    'INSERT INTO athletes (
                        turn_id, club_member_id, password_hash, must_change_password, first_name, last_name, birthdate,
                        street, zip, city, mobile, email, notes, mother_name, mother_mobile, father_name, father_mobile
                    ) VALUES (
                        :turn_id, NULL, :password_hash, 1, :first_name, :last_name, :birthdate,
                        :street, :zip, :city, :mobile, :email, :notes, :mother_name, :mother_mobile, :father_name, :father_mobile
                    )'
                );
                $insert->execute([
                    'turn_id' => null,
                    'password_hash' => password_hash($initialPassword, PASSWORD_DEFAULT),
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'birthdate' => $birthdate,
                    'street' => trim((string) ($_POST['street'] ?? '')) ?: null,
                    'zip' => trim((string) ($_POST['zip'] ?? '')) ?: null,
                    'city' => trim((string) ($_POST['city'] ?? '')) ?: null,
                    'mobile' => trim((string) ($_POST['mobile'] ?? '')) ?: null,
                    'email' => trim((string) ($_POST['email'] ?? '')) ?: null,
                    'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
                    'mother_name' => trim((string) ($_POST['mother_name'] ?? '')) ?: null,
                    'mother_mobile' => trim((string) ($_POST['mother_mobile'] ?? '')) ?: null,
                    'father_name' => trim((string) ($_POST['father_name'] ?? '')) ?: null,
                    'father_mobile' => trim((string) ($_POST['father_mobile'] ?? '')) ?: null,
                ]);

                $athleteId = (int) $pdo->lastInsertId();
                attach_athlete_to_group($pdo, $athleteId, (int) $invitation['group_id']);
                $pdo->prepare('UPDATE invitations SET usage_count = usage_count + 1 WHERE id = :id')->execute(['id' => $invitation['id']]);

                audit_log('create', 'athlete', $athleteId, ['source' => 'invitation']);
                audit_log('create', 'athlete_group_membership', $athleteId, ['group_id' => $invitation['group_id'], 'source' => 'invitation_new']);

                $success = 'Registrierung erfolgreich. Der Sportler wurde der Gruppe hinzugefügt.';
                $newCredentials = ['initial_password' => $initialPassword];
                $inviteGroupLink = effective_group_join_link($invitation);
                if ($inviteGroupLink !== null) {
                    $postRegistrationGroupLink = $inviteGroupLink;
                }
                $registrationCreated = true;
                $registrationSummary = [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'birthdate' => $birthdate,
                    'mobile' => trim((string) ($_POST['mobile'] ?? '')),
                    'email' => trim((string) ($_POST['email'] ?? '')),
                    'street' => trim((string) ($_POST['street'] ?? '')),
                    'zip' => trim((string) ($_POST['zip'] ?? '')),
                    'city' => trim((string) ($_POST['city'] ?? '')),
                    'initial_password' => $initialPassword,
                    'app_url' => app_url(''),
                    'group_join_url' => $postRegistrationGroupLink,
                ];
            }
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

$pageTitle = 'Einladung';
if ($invitation) {
    $pageTitle = 'Einladung für ' . $invitation['group_name'];
}
render_header($pageTitle, $user);
?>
<?php foreach ($errors as $error): ?>
    <div class="flash flash-error"><?php echo e($error); ?></div>
<?php endforeach; ?>
<?php if ($success && !$registrationCreated): ?>
    <div class="flash flash-success"><?php echo e($success); ?></div>
<?php endif; ?>

<?php if ($newCredentials !== null && !$registrationCreated): ?>
    <div class="flash flash-success">
        Zugangsdaten: Login mit Vorname + Nachname, Initialpasswort <code><?php echo e((string) $newCredentials['initial_password']); ?></code>
    </div>
<?php endif; ?>
<?php if ($registrationCreated && $registrationSummary !== null): ?>
    <section class="form-card" style="border:2px solid #047857;background:#ecfdf5">
        <h2 style="margin:0 0 12px;font-size:1.7rem;color:#065f46">Die Anmeldung hat funktioniert.</h2>

        <h3 style="margin:0 0 8px">Registrierte Daten</h3>
        <p style="margin:0 0 6px"><strong>Name:</strong> <?php echo e((string) $registrationSummary['first_name'] . ' ' . (string) $registrationSummary['last_name']); ?></p>
        <p style="margin:0 0 6px"><strong>Geburtsdatum:</strong> <?php echo e((string) $registrationSummary['birthdate']); ?></p>
        <?php if ((string) $registrationSummary['mobile'] !== ''): ?>
            <p style="margin:0 0 6px"><strong>Mobilnummer:</strong> <?php echo e((string) $registrationSummary['mobile']); ?></p>
        <?php endif; ?>
        <?php if ((string) $registrationSummary['email'] !== ''): ?>
            <p style="margin:0 0 6px"><strong>E-Mail:</strong> <?php echo e((string) $registrationSummary['email']); ?></p>
        <?php endif; ?>
        <?php
        $address = trim((string) $registrationSummary['street']);
        $zipCity = trim((string) $registrationSummary['zip'] . ' ' . (string) $registrationSummary['city']);
        $addressLine = trim($address . ' ' . $zipCity);
        ?>
        <?php if ($addressLine !== ''): ?>
            <p style="margin:0 0 14px"><strong>Adresse:</strong> <?php echo e($addressLine); ?></p>
        <?php else: ?>
            <p style="margin:0 0 14px"><strong>Adresse:</strong> -</p>
        <?php endif; ?>
    </section>

    <section class="form-card" style="margin-top:14px">
        <h2 style="margin:0 0 12px">Nächste Schritte</h2>
        <h3 style="margin:0 0 8px">Daten jederzeit einsehen und ändern in der Vereins-App</h3>
        <p style="margin:0 0 6px">
            <a href="<?php echo e((string) $registrationSummary['app_url']); ?>" target="_blank" rel="noopener"><?php echo e((string) $registrationSummary['app_url']); ?></a>
        </p>
        <p style="margin:0 0 12px">
            <strong>Initial-Passwort:</strong>
            <code><?php echo e((string) $registrationSummary['initial_password']); ?></code>
        </p>

        <h3 style="margin:0 0 8px">Messenger-Gruppen-Link</h3>
        <?php if ((string) ($registrationSummary['group_join_url'] ?? '') !== ''): ?>
            <p style="margin:0 0 12px">
                <a href="<?php echo e((string) $registrationSummary['group_join_url']); ?>" target="_blank" rel="noopener"><?php echo e((string) $registrationSummary['group_join_url']); ?></a>
            </p>
        <?php else: ?>
            <p style="margin:0 0 12px" class="muted">Aktuell kein Messenger-Gruppen-Link hinterlegt.</p>
        <?php endif; ?>

        <h3 style="margin:0 0 8px">Fragen?</h3>
        <p style="margin:0">An den/die Übungsleiter/in wenden.</p>
    </section>
<?php endif; ?>
<?php if ($postRegistrationGroupLink !== null && !$registrationCreated): ?>
    <div class="flash flash-success">
        Bitte jetzt auf den Gruppen-Link klicken:
        <a href="<?php echo e($postRegistrationGroupLink); ?>" target="_blank" rel="noopener"><?php echo e($postRegistrationGroupLink); ?></a>
    </div>
<?php endif; ?>

<?php if (!$invitation): ?>
    <div class="form-card">
        <h2>Kein gültiger Einladungs-Token</h2>
        <p>Bitte Link aus QR-Code/Einladung komplett verwenden.</p>
    </div>
<?php elseif ($isExpired): ?>
    <div class="form-card">
        <h2>Einladung abgelaufen</h2>
        <p>Diese Einladung ist seit <?php echo e((string) $invitation['expires_at']); ?> nicht mehr gültig.</p>
    </div>
<?php else: ?>
    <?php if (!$registrationCreated): ?>
        <div class="form-card">
            <h2>Gruppe: <?php echo e((string) $invitation['group_name']); ?></h2>
            <p class="muted"><?php echo e((string) ($invitation['group_description'] ?? '')); ?></p>
            <p>Gültig bis: <?php echo e((string) $invitation['expires_at']); ?></p>

            <?php if ($user && $user['role'] === 'sportler'): ?>
                <form method="post">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="token" value="<?php echo e($token); ?>">
                    <input type="hidden" name="action" value="join_logged_in">
                    <button type="submit">Als angemeldeter Sportler dieser Gruppe beitreten</button>
                </form>
            <?php elseif ($user && $user['role'] !== 'sportler'): ?>
                <div class="flash flash-error">Du bist als <?php echo e(role_label((string) $user['role'])); ?> angemeldet. Fuer Sportler-Registrierung bitte ausloggen.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!$registrationCreated): ?>
        <div class="form-card" style="margin-top:14px">
            <h3>Neue Sportler-Registrierung</h3>
            <form method="post">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="token" value="<?php echo e($token); ?>">
                <input type="hidden" name="action" value="create_new">

                <section class="invitation-section invitation-section-core">
                    <h4>Basisdaten</h4>
                    <div class="two-col">
                        <div>
                            <label for="first_name">Vorname *</label>
                            <input id="first_name" name="first_name" value="<?php echo e((string) ($_POST['first_name'] ?? '')); ?>" required>
                        </div>
                        <div>
                            <label for="last_name">Nachname *</label>
                            <input id="last_name" name="last_name" value="<?php echo e((string) ($_POST['last_name'] ?? '')); ?>" required>
                        </div>
                        <div>
                            <label for="birthdate">Geburtsdatum *</label>
                            <input id="birthdate" name="birthdate" type="date" value="<?php echo e((string) ($_POST['birthdate'] ?? '')); ?>" required>
                        </div>
                    </div>
                </section>

                <section class="invitation-section invitation-section-contact">
                    <h4>Kontakt</h4>
                    <div class="two-col">
                        <div>
                            <label for="mobile">Mobilnummer</label>
                            <input id="mobile" name="mobile" value="<?php echo e((string) ($_POST['mobile'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="email">E-Mail</label>
                            <input id="email" name="email" type="email" value="<?php echo e((string) ($_POST['email'] ?? '')); ?>">
                        </div>
                    </div>
                </section>

                <section class="invitation-section invitation-section-address">
                    <h4>Adresse</h4>
                    <div class="two-col">
                        <div>
                            <label for="street">Straße + Hausnummer</label>
                            <input id="street" name="street" value="<?php echo e((string) ($_POST['street'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="zip">PLZ</label>
                            <input id="zip" name="zip" value="<?php echo e((string) ($_POST['zip'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="city">Ort</label>
                            <input id="city" name="city" value="<?php echo e((string) ($_POST['city'] ?? '')); ?>">
                        </div>
                    </div>
                </section>

                <section class="invitation-section invitation-section-parents">
                    <h4>Elternkontakte</h4>
                    <div class="two-col">
                        <div>
                            <label for="mother_name">Mama Name</label>
                            <input id="mother_name" name="mother_name" value="<?php echo e((string) ($_POST['mother_name'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="mother_mobile">Mama Handy</label>
                            <input id="mother_mobile" name="mother_mobile" value="<?php echo e((string) ($_POST['mother_mobile'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="father_name">Papa Name</label>
                            <input id="father_name" name="father_name" value="<?php echo e((string) ($_POST['father_name'] ?? '')); ?>">
                        </div>
                        <div>
                            <label for="father_mobile">Papa Handy</label>
                            <input id="father_mobile" name="father_mobile" value="<?php echo e((string) ($_POST['father_mobile'] ?? '')); ?>">
                        </div>
                    </div>
                </section>

                <section class="invitation-section invitation-section-notes">
                    <h4>Bemerkungen</h4>
                    <div>
                        <label for="notes" class="muted">Optional</label>
                        <textarea id="notes" name="notes"><?php echo e((string) ($_POST['notes'] ?? '')); ?></textarea>
                    </div>
                </section>

                <div class="invitation-note-box">
                    <p class="invitation-note-info" style="margin:0">
                    <span class="invitation-note-icon" aria-hidden="true">i</span>
                    In die Gruppenliste eintragen. Dies ist unabhängig von einer Vereinsmitgliedschaft.
                    </p>
                </div>
                <button type="submit">Registrieren und Gruppe beitreten</button>
            </form>
        </div>

        <?php if ($duplicate): ?>
            <div class="form-card" style="margin-top:14px">
                <h3>Duplikat erkannt</h3>
                <p>Sportler bereits angelegt, soll er verwendet werden?</p>
                <p><strong><?php echo e((string) $duplicate['last_name'] . ', ' . $duplicate['first_name']); ?></strong> (<?php echo e((string) $duplicate['birthdate']); ?>)</p>
                <form method="post" class="inline-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="token" value="<?php echo e($token); ?>">
                    <input type="hidden" name="action" value="use_existing">
                    <input type="hidden" name="existing_athlete_id" value="<?php echo e((string) $duplicate['id']); ?>">
                    <button type="submit">Bestehenden Sportler verwenden</button>
                </form>
            </div>
        <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
<?php render_footer(); ?>
