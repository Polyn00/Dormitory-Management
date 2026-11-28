<?php
  session_start();
  require_once __DIR__ . '/../models/Database.php';

  $error = '';

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      $username = isset($_POST['username']) && is_string($_POST['username'])
          ? trim($_POST['username'])
          : '';
      $password = isset($_POST['password']) && is_string($_POST['password'])
          ? $_POST['password']
          : '';

      $stmt = Database::connect()->prepare(
          'SELECT user_id, password_hash, role
           FROM users
           WHERE (username = :username OR email_address = :email_address)
             AND is_active = 1
           LIMIT 2'
      );
      $stmt->execute([
          'username' => $username,
          'email_address' => $username,
      ]);
      $matchingUsers = $stmt->fetchAll();
      $user = count($matchingUsers) === 1 ? $matchingUsers[0] : false;

      $storedPassword = $user['password_hash'] ?? '';
      $passwordInfo = $user ? password_get_info($storedPassword) : ['algo' => null];
      $isLegacyPassword = $user && $passwordInfo['algo'] === null;
      $passwordIsValid = $user && ($isLegacyPassword
          ? hash_equals($storedPassword, $password)
          : password_verify($password, $storedPassword));

      if ($passwordIsValid) {
          if ($isLegacyPassword || password_needs_rehash($storedPassword, PASSWORD_DEFAULT)) {
              $newPasswordHash = password_hash($password, PASSWORD_DEFAULT);
              $upgrade = Database::connect()->prepare(
                  'UPDATE users SET password_hash = ? WHERE user_id = ? AND password_hash = ?'
              );
              $upgrade->execute([$newPasswordHash, $user['user_id'], $storedPassword]);
          }

          session_regenerate_id(true);

          $_SESSION['user_id'] = $user['user_id'];
          $_SESSION['role'] = $user['role'];

          header('Location: ' . ($user['role'] === 'admin'
              ? '../warden/dashboard.php'
              : '../students/dashboard.php'));
          exit;
      }

      $error = 'Wrong username or password. Please try again.';
  }
  ?>

  <!DOCTYPE html>
  <html lang="en">
  <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Sign in | Dormitory Management System</title>
      <link rel="stylesheet" href="../public/css/login.css?v=<?= filemtime(__DIR__ . '/../public/css/login.css') ?>">
  </head>
  <body>

      <main class="login-card">
          <div class="hero">
              <div class="brand">
                  <svg viewBox="0 0 48 48" aria-hidden="true">
                      <path d="M6 22 24 7l18 15v18H6z" fill="none" stroke="currentColor"
                          stroke-width="3" stroke-linejoin="round"/>
                      <path d="M19 42V27h10v15" fill="none" stroke="currentColor" stroke-width="3"/>
                  </svg>
              </div>
          </div>

          <section class="panel" aria-labelledby="sign-in-title">
              <div class="panel-content">
                  <h1 id="sign-in-title">Sign in</h1>
                  <form class="form" method="post" autocomplete="on">
                      <?php if ($error): ?>
                          <p class="error" role="alert">
                              <?= htmlspecialchars($error) ?>
                          </p>
                      <?php endif; ?>
                      <label for="username">Username or email address</label>
                      <input
                          id="username"
                          name="username"
                          type="text"
                          maxlength="254"
                          autocomplete="username"
                          placeholder="Username or email"
                          value="<?= htmlspecialchars($username ?? '') ?>"
                          required<?= $error ? ' autofocus' : '' ?>
                      >
                      <label for="password">Password</label>
                      <div class="pw">
                          <input
                              id="password"
                              name="password"
                              type="password"
                              autocomplete="current-password"
                              placeholder="Enter your password"
                              required
                          >
                          <button type="button" class="eye" id="toggle" aria-label="Show password">
                              <svg viewBox="0 0 24 24" width="20" height="20" fill="none"
                                  stroke="currentColor" stroke-width="2"
                                  stroke-linecap="round" stroke-linejoin="round">
                                  <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/>
                                  <circle cx="12" cy="12" r="3"/>
                              </svg>
                          </button>
                      </div>
                      <button type="submit" class="btn">Sign in</button>
                  </form>
                  <a class="home-link" href="../index.php">Back to home</a>
              </div>
          </section>
      </main>

      <script>
          const pw = document.getElementById('password');
          const btn = document.getElementById('toggle');

          btn.addEventListener('click', () => {
              const show = pw.type === 'password';
              pw.type = show ? 'text' : 'password';
              btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
          });
      </script>

  </body>
  </html>
