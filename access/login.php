<?php
  require_once __DIR__ . '/../partials/session.php';
  require_once __DIR__ . '/../models/database.php';
  require_once __DIR__ . '/_helpers.php';

  $error = '';
  $connection = Database::connect();
  $roomIdValue = $_SERVER['REQUEST_METHOD'] === 'POST'
      ? ($_POST['room_id'] ?? '')
      : ($_GET['room_id'] ?? '');
  $roomId = auth_read_room_id($connection, $roomIdValue);
  $csrfToken = auth_csrf_token();

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      $username = isset($_POST['username']) && is_string($_POST['username'])
          ? trim($_POST['username'])
          : '';
      $password = isset($_POST['password']) && is_string($_POST['password'])
          ? $_POST['password']
          : '';

      if (!auth_csrf_is_valid($_POST['csrf_token'] ?? null)) {
          $error = 'Your session expired. Reload the page and try again.';
      }

      $stmt = $connection->prepare(
          'SELECT user_id, password_hash, role, is_active, registration_status, registration_room_id
           FROM users
           WHERE (username = :username OR email_address = :email_address)
           LIMIT 2'
      );
      if ($error === '') {
          $stmt->execute([
              'username' => $username,
              'email_address' => $username,
          ]);
          $matchingUsers = $stmt->fetchAll();
          $user = count($matchingUsers) === 1 ? $matchingUsers[0] : false;
      } else {
          $user = false;
      }

      $storedPassword = $user['password_hash'] ?? '';
      $passwordInfo = $user ? password_get_info($storedPassword) : ['algo' => null];
      $isLegacyPassword = $user && $passwordInfo['algo'] === null;
      $passwordIsValid = $user && ($isLegacyPassword
          ? hash_equals($storedPassword, $password)
          : password_verify($password, $storedPassword));

      if ($passwordIsValid) {
          if ((int) $user['is_active'] !== 1
              || !in_array($user['role'], ['admin', 'student'], true)) {
              $error = 'Your account is inactive or requires administrator review. Contact the dormitory administrator for assistance.';
          } else {
              if ($isLegacyPassword || password_needs_rehash($storedPassword, PASSWORD_DEFAULT)) {
                  $newPasswordHash = password_hash($password, PASSWORD_DEFAULT);
                  $upgrade = $connection->prepare(
                      'UPDATE users SET password_hash = ? WHERE user_id = ? AND password_hash = ?'
                  );
                  $upgrade->execute([$newPasswordHash, $user['user_id'], $storedPassword]);
              }

              session_regenerate_id(true);

              $_SESSION['user_id'] = $user['user_id'];
              $_SESSION['role'] = $user['role'];

              if ($user['role'] === 'admin') {
                  $destination = '../warden/dashboard.php';
              } else {
                  $returnRoomId = $roomId > 0
                      ? $roomId
                      : auth_read_room_id($connection, $user['registration_room_id'] ?? 0);
                  $destination = auth_room_return_url($connection, $returnRoomId);
              }
              header('Location: ' . $destination);
              exit;
          }
      }

      if ($error === '') {
          $error = 'Wrong username or password. Please try again.';
      }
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
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                      <?php if ($roomId > 0): ?>
                          <input type="hidden" name="room_id" value="<?= (int) $roomId ?>">
                      <?php endif; ?>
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
                      <a class="forgot-link" href="forgot_password.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Forgot password?</a>
                      <button type="submit" class="btn">Sign in</button>
                  </form>
                  <p class="auth-switch">Don't have an account? <a href="signup.php<?= htmlspecialchars(auth_room_query($roomId), ENT_QUOTES, 'UTF-8') ?>">Sign up</a></p>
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
