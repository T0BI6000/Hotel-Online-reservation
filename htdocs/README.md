# RESERVA - Hotel Reservation System
## Real-Time Efficient System for Electronic Reservation and Visitor Assistance
### College of International Hospitality Management, UPH System Cauayan

---

## 📁 Folder Structure

```
RESERVA/
├── config/
│   └── db.php              # Database & API configuration
├── includes/
│   ├── auth.php            # Session & authentication helpers
│   └── mailer.php          # Email notification (PHPMailer)
├── user/
│   ├── dashboard.php       # User booking list
│   ├── book.php            # Room booking form
│   ├── payment.php         # PayMongo payment page
│   ├── payment_success.php # Payment confirmation
│   └── booking_detail.php  # Booking detail & refund request
├── admin/
│   ├── dashboard.php       # Admin overview with charts
│   ├── sidebar.php         # Sidebar navigation
│   ├── reservations.php    # Manage all reservations
│   ├── rooms.php           # Room CRUD management
│   ├── housekeeping.php    # Room cleaning status
│   ├── addons.php          # Add-on amenities management
│   ├── refunds.php         # Refund request management
│   ├── analytics.php       # Data analytics with charts
│   └── reports.php         # Downloadable CSV reports
├── assets/
│   └── css/style.css       # Main stylesheet
├── index.php               # Homepage (room listing)
├── login.php               # Login page
├── register.php            # Register page
├── logout.php              # Logout
├── composer.json           # PHPMailer dependency
└── reserva_db.sql          # Database schema
```

---

## 🚀 Setup Instructions (Hostinger)

### Step 1: Upload Files
- Upload all files to your Hostinger `public_html` folder via File Manager or FTP

### Step 2: Create Database
- Go to Hostinger → Databases → Create new MySQL database
- Import `reserva_db.sql` via phpMyAdmin

### Step 3: Configure Settings
Open `config/db.php` and update:
```php
define('DB_HOST', 'localhost');
define('DB_USER', 'your_db_username');
define('DB_PASS', 'your_db_password');
define('DB_NAME', 'reserva_db');
define('SITE_URL', 'https://yourdomain.com');
define('PAYMONGO_PUBLIC_KEY', 'pk_live_...');
define('PAYMONGO_SECRET_KEY', 'sk_live_...');
define('MAIL_USERNAME', 'your@gmail.com');
define('MAIL_PASSWORD', 'your_app_password');
```

### Step 4: Install PHPMailer
Via SSH or Hostinger terminal:
```bash
composer install
```
Or manually download PHPMailer from https://github.com/PHPMailer/PHPMailer and put in `vendor/` folder.

### Step 5: Login
- **Admin:** admin@reserva.com / password: `password` (change after first login!)
- **Users:** Register via register.php

---

## 🔑 PayMongo Setup
1. Go to https://dashboard.paymongo.com
2. Create account and get API keys
3. Add keys to config/db.php
4. Set webhook URL: `https://yourdomain.com/api/webhook.php`

---

## 📧 Gmail SMTP Setup
1. Enable 2FA on Gmail
2. Go to Google Account → Security → App Passwords
3. Generate app password for "Mail"
4. Put in config/db.php as MAIL_PASSWORD

---

## ✅ System Features
- Online room reservation with real-time availability
- Real-time room availability calendar
- Multiple room type management (Standard, Deluxe, Suite)
- Discount management (Senior 20%, PWD 20%, Child 10%)
- 15-day advance booking = 50% downpayment policy
- Refund request and management module
- Housekeeping room status management
- Add-on amenities (towel, pillow, blanket, etc.)
- PayMongo payment gateway integration
- Automated email notifications (booking, cancellation)
- Data analytics dashboard with charts
- Inventory and reservation reports (CSV download)
- Admin dashboard with statistics

---

## 🛠️ Tech Stack
- **Frontend:** HTML, CSS, JavaScript, Chart.js
- **Backend:** PHP 8.x
- **Database:** MySQL
- **Payment:** PayMongo API
- **Email:** PHPMailer + Gmail SMTP
- **Hosting:** Hostinger
