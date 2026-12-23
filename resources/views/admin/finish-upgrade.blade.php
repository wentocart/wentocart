<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Finish upgrade — WentoCart</title>
    <style nonce="{{ $cspNonce ?? '' }}">
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1.5rem;
            font-family: "Segoe UI", "Helvetica Neue", Arial, sans-serif; color: #14212b;
            background: linear-gradient(165deg, #f3f6f8 0%, #e8eef0 100%); }
        .card { width: 100%; max-width: 30rem; background: #fff; border: 1px solid rgba(20,33,43,.08); border-radius: 14px;
            box-shadow: 0 18px 40px rgba(20,33,43,.08); padding: 2rem; }
        h1 { margin: 0 0 .4rem; font-size: 1.45rem; }
        .versions { display: inline-block; margin: 0 0 1rem; padding: .25rem .7rem; border-radius: 999px; background: #ccfbf1; color: #0f766e; font-weight: 600; font-size: .9rem; }
        p { margin: 0 0 1rem; line-height: 1.5; color: #3d4c56; }
        ol { margin: 0 0 1.25rem; padding-left: 1.2rem; color: #3d4c56; line-height: 1.6; }
        label { display: block; font-weight: 600; font-size: .9rem; margin: 0 0 .35rem; }
        input[type=email], input[type=password] { width: 100%; padding: .65rem .75rem; border: 1px solid #cfd8dd; border-radius: 8px; font-size: 1rem; margin: 0 0 1rem; }
        .check { display: flex; gap: .5rem; align-items: flex-start; font-weight: 400; color: #5b6b76; font-size: .88rem; margin-bottom: 1.25rem; }
        button { width: 100%; padding: .8rem; border: 0; border-radius: 8px; background: #0f766e; color: #fff; font-size: 1rem; font-weight: 600; cursor: pointer; }
        button[disabled] { opacity: .7; cursor: wait; }
        .error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; border-radius: 8px; padding: .75rem; margin: 0 0 1rem; font-size: .92rem; }
        .muted { font-size: .85rem; color: #5b6b76; margin: 1rem 0 0; }
    </style>
</head>
<body>
<main class="card">
    <h1>Finish upgrading WentoCart</h1>
    <span class="versions">{{ $from }} → {{ $to }}</span>
    <p>The new files are in place. One last step updates your database. Your storefront shows a maintenance page until it is done.</p>
    <ol>
        <li>A backup of your database and core files is made first.</li>
        <li>The database updates are applied. Products, orders and customers are kept.</li>
        <li>You sign in to the admin as usual.</li>
    </ol>
    @if ($error !== '')
        <div class="error" role="alert">{{ $error }}</div>
    @endif
    <form method="post" action="{{ $action }}" id="finish-upgrade">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <label for="email">Super admin email</label>
        <input id="email" name="email" type="email" value="{{ $email }}" autocomplete="username" required>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <label class="check"><input type="checkbox" name="skip_backup" value="1"> Continue without a backup (only if you made one yourself)</label>
        <button type="submit" id="finish-upgrade-submit">Upgrade now</button>
    </form>
    <p class="muted">This can take a few minutes on a large shop. Keep this page open.</p>
</main>
<script nonce="{{ $cspNonce ?? '' }}">
    document.getElementById('finish-upgrade').addEventListener('submit', function () {
        var b = document.getElementById('finish-upgrade-submit');
        b.disabled = true;
        b.textContent = 'Upgrading… keep this page open';
    });
</script>
</body>
</html>
