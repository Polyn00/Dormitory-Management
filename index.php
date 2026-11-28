<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Explore room assignments, booking history, dormitory payments, and maintenance management in Dormitory Management System.">
    <title>Dormitory Management System</title>
    <link rel="stylesheet" href="public/css/landing.css">
</head>
<body id="home">
    <header class="site-header">
        <div class="brand">
            <svg viewBox="0 0 48 48" aria-hidden="true">
                <path d="M6 22 24 7l18 15v18H6z" fill="none" stroke="currentColor"
                    stroke-width="3" stroke-linejoin="round"/>
                <path d="M19 42V27h10v15" fill="none" stroke="currentColor" stroke-width="3"/>
            </svg>
            <span>Dormitory Management System</span>
        </div>
        <nav class="site-nav" aria-label="Main navigation">
            <a href="#home">Home</a>
            <a href="#rooms">Rooms</a>
            <a href="#bookings">Bookings</a>
            <a href="#payments">Payments</a>
            <a href="#maintenance">Maintenance</a>
        </nav>
        <a class="button header-sign-in" href="access/login.php">Sign in</a>
    </header>

    <main>
        <section class="hero" aria-labelledby="welcome-title">
            <div class="hero-content">
                <h1 id="welcome-title">A safe place to rest,<br> a better place to grow.</h1>
                <p>Students can check their room assignment, review their bookings, and track monthly payments. Administrators can manage rooms, review payments, and track maintenance.</p>
            </div>
        </section>

        <div class="features">
            <section id="rooms" aria-labelledby="rooms-title">
                <h2 id="rooms-title">Rooms</h2>
                <p>Students can see their assigned room. Administrators can manage room capacity and rent and review occupied, reserved, and available beds.</p>
            </section>
            <section id="bookings" aria-labelledby="bookings-title">
                <h2 id="bookings-title">Bookings</h2>
                <p>Students can review their booking history, dates, and statuses. Administrators can review bookings and approve, reject, or cancel them.</p>
            </section>
            <section id="payments" aria-labelledby="payments-title">
                <h2 id="payments-title">Payments</h2>
                <p>Students can view monthly balances and payment history and report Cash or GCash payments for administrator verification.</p>
            </section>
            <section id="maintenance" aria-labelledby="maintenance-title">
                <h2 id="maintenance-title">Maintenance</h2>
                <p>Administrators can review room maintenance requests and track each one from pending through completion.</p>
            </section>
        </div>
    </main>
</body>
</html>
