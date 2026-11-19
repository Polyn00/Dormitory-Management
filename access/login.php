
  <?php
  session_start();
  require_once __DIR__ . '/../models/Database.php';

  $error = '';

  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      $username = trim($_POST['username'] ?? '');
      $password = $_POST['password'] ?? '';

      $stmt = Database::connect()->prepare(
          "SELECT * FROM users WHERE username = ? AND is_active = 1"
      );
      $stmt->execute([$username]);
      $user = $stmt->fetch();

      if ($user && $password === $user['password_hash']) {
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
      <link rel="stylesheet" href="../public/css/login.css">
  </head>
  <body>

      <main class="shell">

          <section class="hero">

    <div class="brand">
        <svg viewBox="0 0 48 48" aria-hidden="true">
            <path d="M6 22 24 7l18 15v18H6z"
                  fill="none" stroke="currentColor"
                  stroke-width="3" stroke-linejoin="round"/>
            <path d="M19 42V27h10v15"
                  fill="none" stroke="currentColor"
                  stroke-width="3"/>
        </svg>

        <div>
            <h3>Dormitory</h3>
            <span>Management System</span>
        </div>
    </div>

    <div class="hero-text">
                  <h2>A safe place to rest, a better place to grow.</h2>
                  <p>Rooms, payments and requests for every student, in one place.</p>
              </div>
          </section>

          <section class="panel">
              <form class="form" method="post" autocomplete="on">

                  <svg class="logo" viewBox="0 0 48 48" aria-hidden="true">
                      <path d="M6 22 24 7l18 15v18a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2z" fill="#3f8f2f"/>
                      <rect x="19" y="26" width="10" height="16" rx="1.5" fill="#fff"/>
                  </svg>

                  <h1>Welcome Home</h1>
                  <p class="sub">Enter your username and password to access your account.</p>

                  <?php if ($error): ?>
                      <p class="error" role="alert">
                          <?= htmlspecialchars($error) ?>
                      </p>
                  <?php endif; ?>

                  <label for="username">Username</label>
                  <input
                      id="username"
                      name="username"
                      type="text"
                      placeholder="Enter your username"
                      value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                      required autofocus
                  >

                  <label for="password">Password</label>
                  <div class="pw">
                      <input
                          id="password"
                          name="password"
                          type="password"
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

                 <p class="sub"> Sign in to manage your dormitory and student records.</p>

                  <button type="submit" class="btn">Sign in</button>

              </form>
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
