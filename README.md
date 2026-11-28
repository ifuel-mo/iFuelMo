
# iFuel-Mo

### An IoT-Based Fuel Monitoring and Smart Refueling Decision Support System for Motorcycle Riders

![Project](https://img.shields.io/badge/Project-iFuel--Mo-22c55e)
![PHP](https://img.shields.io/badge/Backend-PHP-777BB4)
![MySQL](https://img.shields.io/badge/Database-MySQL-4479A1)
![JavaScript](https://img.shields.io/badge/Frontend-JavaScript-F7DF1E)
![IoT](https://img.shields.io/badge/IoT-ESP32-orange)

---

## 📌 About iFuel-Mo

**iFuel-Mo** is an IoT-based motorcycle fuel monitoring and smart refueling decision support system designed to help motorcycle riders monitor their fuel levels, estimate remaining fuel, and make better refueling decisions.

The system integrates an ESP32-based IoT device with a web-based application to provide users with accessible fuel information through their smartphones, tablets, and computers.

Instead of relying only on manual fuel checking, iFuel-Mo aims to provide a more convenient way to monitor motorcycle fuel status and access useful information about fuel consumption, nearby fuel stations, and expected fuel price changes.

The platform also includes an administrator interface for managing system information and fuel price forecasts.

### 🎯 Project Objectives

- Develop an IoT-based motorcycle fuel monitoring system.
- Provide real-time or periodically updated fuel-level information.
- Help motorcycle riders estimate their remaining fuel and driving range.
- Provide low-fuel alerts and refueling recommendations.
- Help users discover fuel stations and plan trips.
- Display fuel price trends and expected price changes.
- Provide an administration interface for managing system data.

---

## ✨ Features

### 👤 User Side

**1. User Authentication**
- User registration and login.
- Secure account access.
- User-specific motorcycle information.

**2. Motorcycle Registration**
- Register motorcycle information.
- Select motorcycle brand and model.
- Set motorcycle year.
- Enter fuel tank capacity.
- Enter plate number.
- Select fuel type.

**3. Fuel Monitoring Dashboard**
- View current fuel percentage.
- View remaining fuel in liters.
- View estimated driving range in kilometers.
- Visual fuel-level gauge.
- Monitor device connection status.
- View the latest available fuel readings.

**4. Fuel Alert Threshold**
- Set a custom low-fuel percentage.
- Receive warnings when fuel reaches the configured threshold.

**5. Refueling Recommendations**
- Get assistance finding a suitable refueling stop.
- Use available fuel information to support refueling decisions.

**6. Trip Planning**
- Access trip-planning functionality.
- Use location-based information where available.

**7. Fuel Price Forecast**
- View expected fuel price changes.
- Check gasoline, diesel, and kerosene forecasts.
- View expected rollback or price increases.
- See forecast update and effective dates.
- Receive information about possible fuel price changes.

**8. Responsive Design**
- Mobile-friendly interface.
- Desktop-compatible dashboard.
- Responsive settings and navigation.
- User-friendly dark-themed interface.

### 🛠️ Administrator Side

The administrator interface provides tools for managing the system.

**1. Dashboard Management**
- Access administrative features.
- Monitor available system information.

**2. Fuel Price Forecast Management**
- Manage gasoline forecasts.
- Manage diesel forecasts.
- Manage kerosene forecasts.
- Enter expected price changes per liter.
- Select forecast direction:
  - Rollback / Decrease
  - Increase
- Set the effective date.
- Enable or disable forecast visibility on the user dashboard.
- Save forecast changes.

**3. User and System Management**
- Manage available administrative records and system information according to assigned permissions.

---

## ⚙️ How Does iFuel-Mo Work?

iFuel-Mo combines IoT hardware, a web application, and a database to provide motorcycle fuel monitoring.

### System Workflow

```text
       MOTORCYCLE
            |
            v
      FUEL SENSOR
            |
            v
          ESP32
            |
            v
      WI-FI / INTERNET
            |
            v
       PHP API SERVER
            |
            v
       MySQL DATABASE
            |
            v
      WEB APPLICATION
            |
       +----+----+
       |         |
       v         v
    USER       ADMIN
 DASHBOARD   DASHBOARD
       |
       v
  FUEL MONITORING
  FUEL INFORMATION
  ALERTS
  RECOMMENDATIONS
  PRICE FORECAST
```

### Step-by-Step Process

**1. Fuel Detection**

The fuel sensor detects the motorcycle's fuel-related level or sensor reading.

**2. ESP32 Processing**

The ESP32 receives the sensor reading and processes the information according to the configured hardware and calibration.

**3. Data Transmission**

The ESP32 uses a network connection to transmit fuel information to the configured server or data service.

**4. Backend Processing**

The PHP backend handles application requests and retrieves or stores the necessary information.

**5. Database Storage**

MySQL stores the application's records, including user accounts, motorcycle information, device information, and other system data.

**6. Dashboard Display**

The user dashboard displays available fuel information, including:

- Fuel percentage.
- Remaining fuel.
- Estimated driving range.
- Device status.

**7. Decision Support**

The application provides useful information to help motorcycle riders make better refueling decisions.

---

## 🧰 Technologies Used

| Technology | Purpose |
|---|---|
| PHP | Backend development and server-side processing |
| MySQL | Database management |
| HTML5 | Web page structure |
| CSS3 | Styling and responsive design |
| JavaScript | Frontend interactions and dynamic updates |
| ESP32 | IoT microcontroller |
| Fuel Sensor | Fuel-level monitoring |
| Wi-Fi | Device communication |
| GPS / Location Services | Location-based functionality |

Additional services or libraries may be required depending on the deployed version.

---

## 🚀 How to Use iFuel-Mo

### For Users

**Step 1: Create an Account**

1. Open the iFuel-Mo website.
2. Go to the registration page.
3. Enter the required account information.
4. Create your account.

**Step 2: Log In**

1. Enter your registered credentials.
2. Click the Login button.
3. Access your user dashboard.

**Step 3: Register Your Motorcycle**

1. Open Settings.
2. Find the My Motorcycle section.
3. Enter your motorcycle brand.
4. Enter the motorcycle model.
5. Enter the year.
6. Set the tank capacity in liters.
7. Enter the plate number.
8. Select the fuel type.
9. Click Save Motorcycle.

**Step 4: Connect Your IoT Device**

1. Open Device Registration.
2. Follow the device pairing instructions.
3. Enter the required device information.
4. Complete the pairing process.
5. Make sure the ESP32 is powered and connected to Wi-Fi.

**Step 5: Monitor Your Fuel**

Return to the dashboard to view your motorcycle's available fuel information.

**Step 6: Configure Fuel Alerts**

1. Open Settings.
2. Find Alert Threshold.
3. Set your preferred low-fuel percentage.
4. Click Save Threshold.

**Step 7: Use Other Features**

Explore the following features:

- Recommend a Refuel Stop
- Plan a Trip
- Fuel Price Forecast
- Fuel Monitoring Dashboard

---

## 🔐 Administrator Guide

### Accessing the Admin Dashboard

1. Open the iFuel-Mo website.
2. Log in using an administrator account.
3. Navigate to the Admin Dashboard.
4. Select the feature you want to manage.

### Managing Fuel Price Forecasts

1. Open Price Forecast Management.
2. Enter the expected price change for each fuel type.
3. Select the forecast direction.
4. Set the effective date.
5. Enable Display on User Dashboard.
6. Click Save All Forecasts.

### Forecast Direction

| Direction | Description |
|---|---|
| Rollback / Decrease | Expected fuel price reduction |
| Increase | Expected fuel price increase |
| Stable | No expected price change |

**Important:** Forecast amounts represent expected price changes per liter. They do not automatically change actual fuel station prices.

Forecasts are indicative and may differ by station and location.

---

## 💻 Installation and Setup

### Requirements

Before installing iFuel-Mo, prepare the following:

- PHP-compatible web server.
- MySQL or MariaDB database.
- PHP PDO MySQL extension.
- Modern web browser.
- ESP32 development board.
- Compatible fuel sensor.
- Wi-Fi connection.
- Project source code and SQL database file.

### 1. Download the Project

Clone the repository or download the project source code.

```bash
git clone YOUR_REPOSITORY_URL
```

Alternatively, download the ZIP file and extract it into your web server directory.

### 2. Set Up the Database

1. Open phpMyAdmin.
2. Create a new database for iFuel-Mo.
3. Select the database.
4. Open the Import tab.
5. Import the provided SQL file.
6. Wait until the import is completed successfully.

### 3. Configure Database Connection

Open:

```text
config/database.php
```

Update the database credentials according to your environment.

Example:

```php
<?php

$host = "localhost";
$dbname = "your_database";
$username = "root";
$password = "";

?>
```

Use the actual connection structure from your existing project. Do not replace working database connection logic with this simplified example.

### 4. Upload Project Files

For local development, place the project inside your web server directory.

Example:

```text
htdocs/
    iFuel-Mo/
```

For online hosting, upload the project into your hosting account's appropriate web directory.

### 5. Open the Website

For local development:

```text
http://localhost/iFuel-Mo/
```

For online deployment, open your configured website domain.

### 6. Test the System

Verify the following:

- User registration and login.
- Motorcycle registration.
- Dashboard display.
- ESP32 device connection.
- Fuel readings.
- Fuel alert threshold.
- Refueling recommendations.
- Trip planning.
- Fuel price forecast.
- Admin dashboard.

---

## 📁 Project Structure

The following is an example of the application's organization. Actual filenames and directories may vary depending on the deployed version.

```text
iFuel-Mo/
│
├── api/
│   ├── admin/
│   ├── price_trend.php
│   └── ...
│
├── assets/
│   ├── css/
│   │   └── style.css
│   │
│   ├── js/
│   │   └── dashboard.js
│   │
│   └── images/
│
├── config/
│   └── database.php
│
├── includes/
│   └── ...
│
├── index.php
├── admin.php
├── README.md
└── database.sql
```

### Important Directories

| Directory | Description |
|---|---|
| `api/` | PHP API endpoints |
| `assets/css/` | Stylesheets |
| `assets/js/` | JavaScript functionality |
| `assets/images/` | Images and visual resources |
| `config/` | Database and application configuration |
| `includes/` | Shared PHP components |

---

## 🗄️ Database

iFuel-Mo uses MySQL to store and manage application information.

The database supports records related to:

- User accounts.
- Motorcycle registration.
- Device registration.
- Fuel information.
- Fuel price trends and forecasts.
- Other application records.

The exact table structure depends on the supplied SQL database file.

Always back up your database before making structural changes.

---

## 🧪 Testing and Troubleshooting

### Database Error

If the website displays a database error:

1. Check your database credentials.
2. Verify that the database exists.
3. Check the required table names.
4. Check column names used in PHP queries.
5. Inspect the PHP error log.
6. Verify that your database connection is working.

### Device Offline

If the dashboard shows Offline:

1. Check the ESP32 power supply.
2. Verify Wi-Fi connectivity.
3. Check the configured API endpoint.
4. Verify the device registration information.
5. Check whether the server is receiving new readings.

### Incorrect Fuel Reading

If the fuel percentage is incorrect:

1. Check the sensor installation.
2. Verify the motorcycle tank capacity.
3. Review the sensor calibration.
4. Check the latest sensor reading.
5. Verify the fuel calculation.

### Fuel Forecast Not Displaying

If the forecast does not appear:

1. Check the forecast database table.
2. Verify the administrator saved the forecast.
3. Check whether Display on User Dashboard is enabled.
4. Verify the forecast API endpoint.
5. Inspect browser console and network errors.

---

## 🔒 Security Considerations

To maintain a secure deployment:

- Use HTTPS.
- Protect database credentials.
- Use prepared SQL statements.
- Validate user input.
- Implement server-side authentication.
- Protect administrator-only endpoints.
- Use CSRF protection for sensitive requests.
- Never expose private API tokens.
- Back up the database regularly.
- Avoid displaying sensitive database errors to ordinary users.

---

## ⚠️ Limitations

- Fuel monitoring accuracy depends on sensor quality and calibration.
- Live readings depend on device connectivity.
- Estimated driving range is not a guaranteed distance.
- Location-based features require appropriate location permissions and available services.
- Fuel station information may vary by location.
- Fuel price forecasts are estimates and are not guaranteed future prices.
- Actual fuel prices may differ between stations.

---

## 👨‍💻 Project Contributors

**Project:** iFuel-Mo

**Institution:** University of Cebu – Lapu-Lapu and Mandaue

**College:** College of Computer Studies

---

## 📄 Disclaimer

iFuel-Mo is an academic and technological project developed to support motorcycle fuel monitoring and refueling decisions.

The system provides information and estimates based on available sensor readings and application data. It should not replace proper vehicle maintenance, manual fuel verification, or safe motorcycle operation.

Fuel price forecasts are for informational purposes only.

---

## ⭐ Acknowledgment

Thank you for checking out **iFuel-Mo**!

We hope this project demonstrates how Internet of Things (IoT) technology and web development can be combined to create useful solutions for everyday motorcycle riders.

**iFuel-Mo — Smarter Fuel Monitoring, Smarter Refueling Decisions.**
