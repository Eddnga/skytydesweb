<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
$me = require_role('superadmin'); // adding and managing users is for the super admin only

$super = is_super($me);
$allowedRoles = $super ? ['editor', 'admin', 'superadmin'] : ['editor', 'admin'];
$pickRole = fn() => in_array(input('role'), $allowedRoles, true) ? input('role') : 'editor';

if (is_post()) {
    csrf_check();
    $do = input('do');
    $id = (int) input('id');
    if ($do === 'create') {
        $email = strtolower(trim(input('email')));
        $role = $pickRole();
        $how = input('how') === 'password' ? 'password' : 'invite';
        $pass = (string) ($_POST['password'] ?? '');
        if (input('name') === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) flash('error', 'Enter a name and a valid email.');
        elseif ($how === 'password' && ($p = password_problems($pass))) flash('error', 'Temporary password: ' . $p);
        elseif (val('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) flash('error', 'A user with that email already exists.');
        else {
            // an invited user gets an unusable password until they set their own from the email
            $hash = password_hash($how === 'password' ? $pass : bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            $nid = insert('users', ['name' => mb_substr(input('name'), 0, 120), 'email' => $email, 'password_hash' => $hash, 'role' => $role, 'active' => 1,
                'must_change_pw' => $how === 'password' ? 1 : 0, 'created_at' => now()]);
            audit('create', 'users', $nid, ['name' => input('name'), 'email' => $email, 'role' => role_label($role), 'how' => $how === 'invite' ? 'email invite' : 'temporary password']);
            if ($how === 'password') flash('ok', 'User added with a temporary password. Share it with them privately — they must choose their own when they first log in.');
            else {
                $err = email_user_link(row('SELECT * FROM users WHERE id = ?', [$nid]), 'invite', $me['name']);
                if ($err) {
                    $_SESSION['share_link'] = ['who' => input('name'), 'kind' => 'invite', 'link' => user_link($nid, 'invite')];
                    flash('error', 'User added, but the invite email could not be sent (' . $err . '). Share the invite link below instead.');
                } else flash('ok', 'Invite sent to ' . $email . '. The link expires in ' . TOKEN_HOURS['invite'] . ' hours.');
            }
        }
    } elseif ($id && $id !== (int) $me['id']) {
        $target = row('SELECT id, name, email, role, active FROM users WHERE id = ?', [$id]);
        if (!$target) redirect('admin/users.php');
        // only the super admin can change a super admin's account
        if ($target['role'] === 'superadmin' && !$super) {
            audit('access_denied', 'users', $id, ['name' => $target['name'], 'tried' => $do]);
            flash('error', 'Only the super admin can change that account.');
            redirect('admin/users.php');
        }
        $info = ['name' => $target['name'], 'email' => $target['email']];
        if ($do === 'toggle') {
            q('UPDATE users SET active = 1 - active WHERE id = ?', [$id]);
            $info['now'] = $target['active'] ? 'disabled' : 'enabled';
        }
        if ($do === 'role') {
            $role = $pickRole();
            q('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
            $info['from'] = role_label($target['role']);
            $info['to'] = role_label($role);
        }
        if ($do === 'temp_pw') {
            $pass = (string) ($_POST['password'] ?? '');
            if ($p = password_problems($pass)) { flash('error', 'Password: ' . $p); redirect('admin/users.php'); }
            password_changed($id, password_hash($pass, PASSWORD_DEFAULT), true); // signs them out everywhere
            q('DELETE FROM login_attempts WHERE email = ?', [strtolower((string) $target['email'])]);
            $info['how'] = 'temporary password (must change at next login)';
            flash('ok', 'Temporary password set for ' . $target['name'] . '. They have been signed out and must choose their own password when they next log in.');
        }
        if ($do === 'send_reset' || $do === 'send_invite') {
            $kind = $do === 'send_invite' ? 'invite' : 'reset';
            $err = email_user_link(row('SELECT * FROM users WHERE id = ?', [$id]), $kind, $me['name']);
            $info['to'] = $target['email'];
            if ($err) {
                $_SESSION['share_link'] = ['who' => $target['name'], 'kind' => $kind, 'link' => user_link($id, $kind)];
                flash('error', 'The email could not be sent (' . $err . '). Share the link below instead.');
            } else flash('ok', ($kind === 'invite' ? 'Invite' : 'Password reset link') . ' sent to ' . $target['email'] . '. It expires in ' . TOKEN_HOURS[$kind] . ' hours.');
        }
        if ($do === 'get_link') {
            $kind = input('kind') === 'invite' ? 'invite' : 'reset';
            $_SESSION['share_link'] = ['who' => $target['name'], 'kind' => $kind, 'link' => user_link($id, $kind)];
            $info['kind'] = $kind;
        }
        if ($do === 'delete') { require_delete('admin/users.php'); q('DELETE FROM users WHERE id = ?', [$id]); }
        audit('user_' . $do, 'users', $id, $info);
    }
    redirect('admin/users.php');
}
$list = rows('SELECT * FROM users ORDER BY name');
$share = $_SESSION['share_link'] ?? null; unset($_SESSION['share_link']);
admin_header('Users', 'users');
?>
<?php if ($share): ?><div class="card sharebox"><p><b><?= $share['kind'] === 'invite' ? 'Invite' : 'Password reset' ?> link for <?= h($share['who']) ?></b> — works once, expires in <?= TOKEN_HOURS[$share['kind']] ?> hours. Send it to them privately (e.g. WhatsApp). It is shown only now.</p>
  <div class="sharerow"><input readonly value="<?= h($share['link']) ?>" aria-label="Link"><button type="button" class="btn sm" data-copy="<?= h($share['link']) ?>">Copy</button></div></div><?php endif; ?>
<div class="toolbar"><span></span><button type="button" class="btn" data-modal-open="addModal"><?= icon('plus', 18) ?> Add user</button></div>
<p class="muted"><strong>Super admin</strong> sees everything, including visitor insights, site health and database tools. Only the super admin can add or remove users and delete anything. <strong>Admins</strong> add and edit content, bookings, quotes and invoices, and see the activity log. <strong>Editors</strong> add and edit content, reviews and leads.</p>
<div class="card table-wrap">
<table class="table">
  <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Last login</th><th>Status</th><th class="right">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($list as $u): $self = (int) $u['id'] === (int) $me['id']; ?>
    <tr>
      <td data-l="Name"><strong><?= h($u['name']) ?></strong><?= $self ? ' <span class="pill">You</span>' : '' ?></td>
      <td data-l="Email"><?= h($u['email']) ?></td>
      <td data-l="Role"><?php if ($self || ($u['role'] === 'superadmin' && !$super)): ?><?= h(role_label($u['role'])) ?><?php else: ?>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="role"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><select name="role" class="sel-sm" data-autosubmit><?php foreach ($allowedRoles as $r): ?><option value="<?= h($r) ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= h(role_label($r)) ?></option><?php endforeach; ?></select></form>
      <?php endif; ?></td>
      <td data-l="Last login" class="muted small"><?= h($u['last_login_at'] ? fdate($u['last_login_at'], 'j M Y, H:i') : 'Never') ?></td>
      <td data-l="Status"><?php $pending = $u['token_kind'] === 'invite' && !$u['pw_changed_at'] && !$u['last_login_at']; $expired = $pending && strtotime((string) $u['token_expires']) < time(); ?>
        <?= !$u['active'] ? '<span class="pill">Disabled</span>' : ($pending ? ($expired ? '<span class="pill warn">Invite expired</span>' : '<span class="pill st-quoted">Invited</span>') : '<span class="pill ok">Active</span>') ?>
        <?= $u['must_change_pw'] ? '<br><span class="small muted">Temporary password</span>' : '' ?></td>
      <td class="right nowrap"><?php if (!$self && ($super || $u['role'] !== 'superadmin')): ?>
        <details class="send"><summary class="btn ghost sm"><?= icon('shield', 16) ?> Password</summary><div class="send-pop">
          <?php if ($pending): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="do" value="send_invite"><button><?= icon('mail', 16) ?> Resend invite email</button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="do" value="get_link"><input type="hidden" name="kind" value="invite"><button><?= icon('chat', 16) ?> Get invite link to share</button></form>
          <?php else: ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="do" value="send_reset"><button><?= icon('mail', 16) ?> Email a reset link</button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="do" value="get_link"><input type="hidden" name="kind" value="reset"><button><?= icon('chat', 16) ?> Get reset link to share</button></form>
          <?php endif; ?>
          <form method="post" class="tempform"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="do" value="temp_pw"><span class="small muted">Or set a temporary password (they must change it at next login):</span><span class="sharerow"><input type="password" name="password" placeholder="Temporary password" minlength="10" required autocomplete="new-password"><button class="btn sm" type="submit">Set</button></span></form>
        </div></details>
        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="toggle"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="btn ghost sm"><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form>
        <form method="post" class="inline" data-confirm="Delete this user? Disabling keeps their history visible."><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="ib danger" title="Delete"><?= icon('trash', 18) ?></button></form>
      <?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<div class="modal" id="addModal" hidden>
  <div class="modal-box narrow" role="dialog" aria-modal="true" aria-labelledby="addTitle">
  <div class="modal-head"><h2 id="addTitle">Add a user</h2><button type="button" class="ib" data-modal-close aria-label="Close"><?= icon('x', 22) ?></button></div>
  <div class="modal-body">
  <form method="post" class="form" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="do" value="create">
    <div class="grid2">
      <label>Name<input name="name" required maxlength="120"></label>
      <label>Email<input type="email" name="email" required></label>
      <label>Role<select name="role"><?php foreach ($allowedRoles as $r): ?><option value="<?= h($r) ?>"><?= h(role_label($r)) ?></option><?php endforeach; ?></select></label>
    </div>
    <fieldset class="how"><legend>How they get in</legend>
      <label class="radio"><input type="radio" name="how" value="invite" checked> <span><b>Email an invite</b> (recommended)<br><span class="small muted">They get a link to choose their own password. Expires in <?= TOKEN_HOURS['invite'] ?> hours; you can resend it.</span></span></label>
      <label class="radio"><input type="radio" name="how" value="password"> <span><b>Set a temporary password</b><br><span class="small muted">You share it privately; they must change it when they first log in.</span></span></label>
      <label class="temppw">Temporary password<input type="password" name="password" minlength="10" autocomplete="new-password"></label>
    </fieldset>
    <div class="actions"><button class="btn"><?= icon('plus', 18) ?> Add user</button><button type="button" class="btn ghost" data-modal-close>Cancel</button></div>
  </form>
  </div></div>
</div>
<?php admin_footer();
