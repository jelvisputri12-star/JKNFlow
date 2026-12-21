# JKNFlow — Smart Healthcare Queue Management System

JKNFlow is a web application for managing healthcare service queues. It brings participant registration, officer workflows, live queue displays, and administrative reporting into one system.

## Features

- **Participants** — Register for services, track queue status and estimated waiting time, receive call notifications, and download queue receipts.
- **Officers** — Call queues, start and complete services, and review service history.
- **Administrators** — Manage users and services, monitor queues, view analytics, export reports, and review activity logs.
- **Queue display** — Show current calls and upcoming queue numbers on a dedicated screen.
- **Service settings** — Configure registration hours and daily queue limits.

Queue views and administrative summaries refresh automatically while their pages are open.

## Technology Stack

- PHP and PDO
- MySQL / MariaDB
- HTML, CSS, and JavaScript
- Bootstrap and Bootstrap Icons

## Local Setup

1. Install XAMPP or another PHP and MySQL environment.
2. Place the project in your web server directory, such as C:/xampp/htdocs/JKNFlow.
3. Start Apache and MySQL.
4. Create an empty database named jknflow_db and import database/schema.sql using phpMyAdmin.
5. Set the database connection values in config/database.php to match your local environment.
6. Open http://localhost/JKNFlow/ in your browser.

The initial schema includes the application tables and the admin, officer, and participant roles. It contains no participant accounts or queue records. The migrations are already included in the initial schema.

## Project Structure

- admin/ — Administration and reporting pages
- assets/ — Styles, scripts, and images
- config/ — Database configuration
- database/ — Initial schema and migrations
- includes/ — Shared helpers and layout
- officer/ — Officer dashboard and history
- participant/ — Participant dashboard and receipts

## Project Status

JKNFlow is an independent healthcare queue management simulation developed for learning and portfolio purposes.
