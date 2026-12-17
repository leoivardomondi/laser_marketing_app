# 🚗 LaserTag Pro Kenya - Marketing & Vehicle Tagging Operations

A mobile-first web application designed for **motor vehicle laser engraving / anti-theft tagging** businesses in Kenya. It empowers field marketers to prospect partner locations (Car Washes, Auto Garages, Petrol Stations), record live GPS visits, prevent duplicate prospecting, book vehicle tagging jobs, prompt customer payments via **M-Pesa connected Paystack**, issue **58mm/80mm small thermal mini-receipts**, and provides operations managers with **live performance dashboards, movement route timelines, and automated email alerts**.

Built strictly with **HTML5, CSS3, JavaScript, PHP, and MySQL** — fully compatible with standard **cPanel shared hosting (Apache/PHP)** with zero Node.js server dependencies, and packaged with a **PWA Manifest & Service Worker** ready for instant **Android `.apk`** generation.

---

## 🌟 Key Business & Technical Features

### 1. Motor Vehicle Laser Tagging Specialty
- **Purpose**: Engraving vehicle registration numbers (e.g. `KDA 123X`, `KDM 458Y`) on personal car parts to deter theft:
  - Side Mirrors (Left & Right)
  - Front Windscreen & Rear Glass
  - Quarter & Vent Windows (Set of 4)
  - Headlight & Tail Light Lenses
  - Catalytic Converter (High-Heat Deep Etch)
  - Wheel Rims & Center Caps
  - Engine Bay & Radiator Identity Plates
  - Full Vehicle Security Packages

### 2. Marketing Partner Prospecting (Car Washes, Garages, Filling Stations)
- **Why**: Car washes, garages, and petrol stations interact daily with vehicle owners. Marketers sign them up as referral partners who earn commission (e.g. KES 300 - 500 per referred vehicle).
- **County Hierarchy**: County &rarr; Sub-County &rarr; Area / Ward (Nairobi, Kiambu, Machakos, Mombasa, Nakuru, etc., with custom area support).
- **Live GPS Map Pinning**: One-tap device GPS capture (`navigator.geolocation`) with interactive Leaflet/OpenStreetMap markers color-coded by partner category.
- **Duplicate Prospecting Prevention**:
  - Automatically calculates real-time distance using the Haversine formula (alerts if an existing partner is within 100 meters).
  - Checks duplicate phone numbers and business names across marketers to avoid overlapping field visits and commission disputes.
- **Storefront / Poster Photo Upload**: Camera snap input (`capture="camera"`) to capture proof of address and poster placement.

### 3. Client Bookings & Paystack M-Pesa Integration
- **Booking Form**: Captures customer name, phone, vehicle reg, make/model, color, parts to tag, date & time.
- **Partner Credit**: Automatically links referring car wash/garage to compute commission accrued and increment lead counters.
- **M-Pesa STK Push Prompt via Paystack**:
  - Triggers Safaricom M-Pesa STK push directly to the customer's phone using Paystack Charge API.
  - Interactive status polling with sandbox fallback.
- **Small Thermal Mini-Receipt (58mm / 80mm ESC/POS)**:
  - Formatted specifically for Bluetooth and USB portable thermal printers.
  - Highlights Vehicle Registration Number, tagged parts breakdown, amounts, and a scannable Security Authentication QR Code.
  - Instant print via standard browser `window.print()`.

### 4. Operations Manager Portal & Movement Timeline
- **Live KPI Dashboard**: Total Visited Locations, Bookings, Completed Vehicles, Collected Revenue, and Partner Commissions.
- **Timeline & Route Inspection**: Select any marketer and date to plot their exact GPS breadcrumb trail and movement route on the map!
- **Marketer Leaderboard**: Tracks visits, booked sales, conversion rates, and revenue per staff member.
- **Partner Referral Leaderboard**: Highlights which car washes and garages generate the highest number of paying clients.
- **Reports & 1-Click CSV Export**: Instant downloads for daily, weekly, or monthly marketing logs and sales spreadsheets.
- **Automated Email Alerts**: Notifies management on every newly pinned partner location and booked laser tagging appointment.

---

## 📁 Project Structure

```
laser_marketing_app/
├── index.php                 # Main single-page mobile web application container
├── manifest.json             # Progressive Web App manifest for Android .APK
├── sw.js                     # Service Worker for offline asset caching
├── schema.sql                # Complete MySQL schema for cPanel phpMyAdmin
├── README.md                 # This documentation
├── api/
│   ├── config.php            # App settings, business contact, Paystack keys, DB credentials
│   ├── db.php                # PDO handler with smart MySQL / SQLite automatic fallback
│   ├── auth.php              # Sign in, sign up, role management (Marketer / Manager)
│   ├── locations.php         # Pinning visits, duplicate check, photo uploads, counties
│   ├── sales.php             # Vehicle bookings, parts checklist, pricing, thermal receipt data
│   ├── paystack.php          # Paystack M-Pesa STK push prompt and transaction verification
│   ├── reports.php           # Dashboard metrics, route breadcrumbs, leaderboard, CSV export
│   └── email_alerts.php      # HTML email notifications for manager and clients
├── assets/
│   ├── css/
│   │   └── app.css           # Mobile-first stylesheet & @media print for 58mm/80mm receipts
│   ├── js/
│   │   └── app.js            # Leaflet map, GPS tracker, duplicate detector, Paystack modal
│   └── icons/
│       ├── icon-192.png      # 192x192 PWA app icon
│       └── icon-512.png      # 512x512 PWA app icon
└── uploads/                  # Storage folder for storefront & poster photos
```

---

## 🚀 How to Host on Standard cPanel (Without Node.js)

### Step 1: Create MySQL Database in cPanel
1. Log into your **cPanel**.
2. Navigate to **MySQL Databases**.
3. Create a new database (e.g., `youruser_lasertag`).
4. Create a new database user and secure password.
5. In **Add User to Database**, select your user and database, and grant **ALL PRIVILEGES**.
6. (Optional) In **phpMyAdmin**, click your database and import `schema.sql`. (Note: The app will also auto-create tables on first run).

### Step 2: Configure `api/config.php`
Copy `api/config.example.php` to `api/config.php`. Keep that copy private.
Set `SUPER_ADMIN_EMAIL` to your address and `SUPER_ADMIN_DEFAULT_PASS` to a unique password of at least 12 characters.
Generate `AUTH_SECRET` with `php -r "echo bin2hex(random_bytes(32));"`. Save it in the private configuration and keep it stable across upgrades.
Review business information, payment details, notification addresses and database settings before deployment.
For an existing deployment, retain the original `api/config.php` and database.

Example database and payment settings
```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'youruser_lasertag');
define('DB_USER', 'youruser_dbuser');
define('DB_PASS', 'YourStrongPassword123');

// Paystack API Keys (from your Paystack Dashboard -> Settings -> API Keys)
define('PAYSTACK_PUBLIC_KEY', 'REPLACE_WITH_YOUR_KEY');
define('PAYSTACK_SECRET_KEY', 'REPLACE_WITH_YOUR_KEY');

// Manager Alert Email
define('MANAGER_ALERT_EMAIL', 'manager@yourdomain.co.ke');
define('SEND_EMAIL_ALERTS', true);
```

### Step 3: Upload to `public_html`
1. Zip the `laser_marketing_app` contents.
2. In cPanel **File Manager**, navigate to `public_html` (or your subdomain folder like `field.yourdomain.co.ke`).
3. Upload the zip and click **Extract**.
4. Ensure the `uploads/` folder has write permissions (`0755` or `0775`).
5. Open your domain in any browser — your app is live!

---

## 📱 How to Turn the Web App into an Android `.apk`

### Method 1: Instant PWA Install on Android (0 Coding / 0 Build Steps)
Since this app is already a full **Progressive Web App (PWA)**:
1. Open your cPanel website URL in Google Chrome on your Android phone.
2. Tap the Chrome three-dot menu (**⋮**) in the top right corner.
3. Tap **"Install app"** (or **"Add to Home screen"**).
4. The app installs as a standalone native app icon on the home screen, opens without any browser address bar, and works offline!

### Method 2: PWABuilder (Generate Ready `.apk` in 2 Minutes)
1. Go to [pwabuilder.com](https://www.pwabuilder.com/) on your computer.
2. Enter your live cPanel URL (e.g. `https://field.yourdomain.co.ke`).
3. Click **Start**. PWABuilder will automatically validate `manifest.json` and `sw.js`.
4. Click **Package for Stores** &rarr; Select **Android**.
5. Click **Generate** / **Download APK**.
6. You now have a signed `.apk` file that you can install directly on all marketer phones or publish to the Google Play Store!

### Method 3: Capacitor WebView Wrapper (Local Android Studio Build)
If you want to compile with custom native Android plugins:
```bash
# On your PC (one-time setup)
npm init @capacitor/app
# Set App Name: LaserTag Pro, App ID: com.lasertag.recorder
cd lasertag-app
npm install @capacitor/android
npx cap add android
```
In `capacitor.config.json`, point to your live cPanel website URL:
```json
{
  "appId": "com.lasertag.recorder",
  "appName": "LaserTag Pro",
  "webDir": "www",
  "server": {
    "url": "https://field.yourdomain.co.ke",
    "cleartext": true
  }
}
```
Then run:
```bash
npx cap open android
```
In Android Studio, click **Build** &rarr; **Build Bundle(s) / APK(s)** &rarr; **Build APK(s)**.

---

## 🧪 Local Testing & Verification

You can test the entire app locally on your machine with XAMPP's PHP:
```powershell
C:\xampp\php\php.exe -S localhost:8000 -t C:\Users\ADMIN\Downloads\laser_marketing_app
```
Then open `http://localhost:8000` in your browser.
## 🔑 Default Super Admin & Email Configuration

- **Super Admin** is configured privately in `api/config.php`.
- **Access Control**: Controlled production access — all public Referrer registrations require Admin approval before sign-in.
- **Email Server** uses your configured alert and SMTP settings. Review these before enabling email.
- **Production & Demo Data**: Starts clean on production (`api/laser_marketing.sqlite`). Admin can toggle between Production and an isolated Demo dataset (`api/laser_marketing_demo.sqlite`) without affecting live records.
