-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Mar 01, 2026 at 02:01 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `appointment_system`
--

-- --------------------------------------------------------

--
-- Table structure for table `action_history`
--

CREATE TABLE `action_history` (
  `id` int(11) NOT NULL,
  `admin_id` int(11) NOT NULL,
  `action_type` varchar(255) NOT NULL,
  `target_table` varchar(255) NOT NULL,
  `target_id` int(11) NOT NULL,
  `timestamp` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `appointments`
--

CREATE TABLE `appointments` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `type` varchar(100) DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `appointment_date` datetime DEFAULT NULL,
  `approved` tinyint(1) DEFAULT NULL,
  `assigned_slot` datetime DEFAULT NULL,
  `extra_info` text DEFAULT NULL,
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  `location` varchar(255) DEFAULT NULL,
  `price` int(11) NOT NULL DEFAULT 0,
  `payment_status` varchar(20) DEFAULT 'Not Paid',
  `assigned_staff_id` int(11) DEFAULT NULL,
  `requirements` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`requirements`)),
  `survey_submitted` tinyint(1) DEFAULT 0,
  `survey_shown` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `payment_reference` varchar(191) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `appointment_history`
--

CREATE TABLE `appointment_history` (
  `id` int(11) NOT NULL,
  `appointment_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `action` varchar(255) NOT NULL,
  `action_date` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `available_slots`
--

CREATE TABLE `available_slots` (
  `id` int(11) NOT NULL,
  `slot_datetime` datetime NOT NULL,
  `is_booked` tinyint(1) DEFAULT 0,
  `is_deleted` tinyint(1) NOT NULL DEFAULT 0,
  `payment_status` enum('Not Paid','Half Paid','Full Paid') DEFAULT 'Not Paid',
  `capacity` int(11) NOT NULL DEFAULT 1,
  `booked_count` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chats`
--

CREATE TABLE `chats` (
  `id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `receiver_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_read` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `custom_slots`
--

CREATE TABLE `custom_slots` (
  `id` int(11) NOT NULL,
  `service_type` varchar(50) DEFAULT NULL,
  `slot_date` date DEFAULT NULL,
  `slot_time` time DEFAULT NULL,
  `baptism_type` varchar(20) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `fixed_schedules`
--

CREATE TABLE `fixed_schedules` (
  `id` int(11) NOT NULL,
  `service_type` varchar(50) DEFAULT NULL,
  `day_of_week` varchar(10) DEFAULT NULL,
  `time_slot` time DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `fixed_schedules`
--

INSERT INTO `fixed_schedules` (`id`, `service_type`, `day_of_week`, `time_slot`, `is_active`) VALUES
(1, 'Wedding', 'mon', '09:00:00', 1),
(2, 'Wedding', 'mon', '10:30:00', 1),
(3, 'Wedding', 'mon', '13:00:00', 1),
(4, 'Wedding', 'mon', '14:30:00', 1),
(5, 'Wedding', 'mon', '16:00:00', 1);

-- --------------------------------------------------------

--
-- Table structure for table `login_history`
--

CREATE TABLE `login_history` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `login_time` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `staff_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `user_id`, `staff_id`, `message`, `is_read`, `created_at`, `status`) VALUES
(66, 16, 0, 'Payment Reminders — Reservation Deposit\r\n\r\nService: Blessing\r\nAppointment #: 10271\r\nScheduled: 2026-04-10 13:00:00\r\n\r\nTotal Fee: ₱1,000.00\r\nDownpayment (50%): ₱500.00\r\n\r\nPlease pay the 50% downpayment within 48 hours from receipt of this notice to confirm your booking. Failure to pay within 48 hours will result in cancellation of your reservation.\r\n\r\nFor payment arrangements or questions, please contact the parish office.\r\nThank you and God bless.', 0, '2026-02-28 10:43:55', 1),
(67, 16, 1, 'Your appointment #10270 has been rejected by admin. Payment status reset to Not Paid.', 0, '2026-02-28 10:51:14', 1),
(68, 16, 0, 'Payment Reminders — Reservation Deposit\r\n\r\nService: Pre-Cana Seminar\r\nAppointment #: 10272\r\nScheduled: 2026-03-14 11:00:00\r\n\r\nTotal Fee: ₱500.00\r\nDownpayment (50%): ₱250.00\r\n\r\nPlease pay the 50% downpayment within 48 hours from receipt of this notice to confirm your booking. Failure to pay within 48 hours will result in cancellation of your reservation.\r\n\r\nFor payment arrangements or questions, please contact the parish office.\r\nThank you and God bless.', 0, '2026-02-28 14:26:03', 1),
(69, 20, 0, 'Payment Reminders — Reservation Deposit\r\n\r\nService: Wedding\r\nAppointment #: 10273\r\nScheduled: 2026-03-27 14:30:00\r\n\r\nTotal Fee: ₱15,000.00\r\nDownpayment (50%): ₱7,500.00\r\n\r\nPlease pay the 50% downpayment within 48 hours from receipt of this notice to confirm your booking. Failure to pay within 48 hours will result in cancellation of your reservation.\r\n\r\nFor payment arrangements or questions, please contact the parish office.\r\nThank you and God bless.', 0, '2026-03-01 10:54:26', 1);

-- --------------------------------------------------------

--
-- Table structure for table `service_availability`
--

CREATE TABLE `service_availability` (
  `id` int(11) NOT NULL,
  `available_date` date NOT NULL,
  `service_type` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `service_overrides`
--

CREATE TABLE `service_overrides` (
  `id` int(11) NOT NULL,
  `service_type` varchar(50) DEFAULT NULL,
  `day_name` enum('MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY') DEFAULT NULL,
  `time_slot` time DEFAULT NULL,
  `baptism_type` varchar(20) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `id` int(11) NOT NULL,
  `skey` varchar(191) NOT NULL,
  `svalue` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`id`, `skey`, `svalue`) VALUES
(1, 'online_payment_enabled', '1');

-- --------------------------------------------------------

--
-- Table structure for table `slot_services`
--

CREATE TABLE `slot_services` (
  `id` int(11) NOT NULL,
  `slot_id` int(11) NOT NULL,
  `service_type` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `slot_trash`
--

CREATE TABLE `slot_trash` (
  `id` int(11) NOT NULL,
  `slot_datetime` datetime DEFAULT NULL,
  `is_booked` int(11) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `slot_trash`
--

INSERT INTO `slot_trash` (`id`, `slot_datetime`, `is_booked`, `created_at`) VALUES
(1, '2025-12-12 10:17:00', 1, '2025-12-07 15:11:11'),
(22, '2025-12-13 11:16:00', 1, '2025-12-09 18:16:19'),
(23, '2026-01-01 11:44:00', 1, '2025-12-09 18:16:24'),
(24, '2025-12-11 14:26:00', 0, '2026-02-01 11:08:06');

-- --------------------------------------------------------

--
-- Table structure for table `staff_services`
--

CREATE TABLE `staff_services` (
  `id` int(11) NOT NULL,
  `staff_id` int(11) NOT NULL,
  `service_type` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `surveys`
--

CREATE TABLE `surveys` (
  `id` int(11) NOT NULL,
  `appointment_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `rating` tinyint(4) NOT NULL,
  `nps` tinyint(4) NOT NULL,
  `helpful` enum('yes','no') DEFAULT 'no',
  `reasons` text DEFAULT NULL,
  `comments` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `service_type` varchar(100) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `surveys`
--

INSERT INTO `surveys` (`id`, `appointment_id`, `user_id`, `rating`, `nps`, `helpful`, `reasons`, `comments`, `created_at`, `service_type`) VALUES
(12, 10260, 17, 3, 1, 'yes', '[\"Clear requirements\",\"Availability of slots\",\"Timeliness\"]', 'srtgagaeh', '2026-02-23 07:11:58', ''),
(13, 10261, 16, 1, 5, 'yes', '[\"Availability of slots\"]', '', '2026-02-23 07:46:23', ''),
(14, 10262, 16, 2, 1, 'no', '[\"Ease of booking\"]', 'hahag', '2026-02-23 07:50:13', '');

-- --------------------------------------------------------

--
-- Table structure for table `transactions`
--

CREATE TABLE `transactions` (
  `id` int(11) NOT NULL,
  `appointment_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `method` varchar(50) DEFAULT 'online',
  `status` varchar(50) DEFAULT 'completed',
  `reference` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transactions`
--

INSERT INTO `transactions` (`id`, `appointment_id`, `user_id`, `amount`, `method`, `status`, `reference`, `created_at`) VALUES
(1, 10258, 16, 15000.00, 'Bank - BDO', 'completed', 'dfe3535', '2026-02-23 05:22:56'),
(2, 10259, 16, 500.00, 'Bank - LandBank', 'completed', 'ert3343', '2026-02-23 05:23:34'),
(3, 10260, 17, 1000.00, 'Bank - BDO', 'rejected', 'ef535', '2026-02-23 07:11:41'),
(4, 10263, 16, 1000.00, 'Bank - BDO', 'completed', 'gsef35353', '2026-02-24 07:41:11'),
(5, 10265, 16, 1000.00, 'Bank - BDO', 'rejected', 'DF4', '2026-02-24 08:31:31'),
(6, 10266, 16, 500.00, 'Bank - BDO', 'rejected', 'vev45', '2026-02-24 08:34:49'),
(7, 10267, 16, 200.00, 'Bank - LandBank', 'completed', '25255356', '2026-02-24 10:09:29'),
(8, 10268, 16, 15000.00, 'Bank - BPI', 'completed', 'rwrww', '2026-02-24 10:22:27'),
(9, 10269, 18, 15000.00, 'Bank - BDO', 'pending', 'sdfgg', '2026-02-28 10:19:30'),
(10, 10270, 16, 15000.00, 'Bank - BDO', 'rejected', 'ergr', '2026-02-28 10:21:48'),
(11, 10271, 16, 1000.00, 'Bank - BDO', 'pending', 'dhd', '2026-02-28 10:44:15'),
(12, 10272, 16, 500.00, 'Bank - BDO', 'pending', 'sefer354', '2026-02-28 14:26:10'),
(13, 10273, 20, 15000.00, 'Bank - BDO', 'pending', 'ada', '2026-03-01 10:54:33');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(100) DEFAULT NULL,
  `birthday` date DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `role` enum('user','admin','staff') NOT NULL DEFAULT 'user',
  `contact` varchar(20) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_deleted` tinyint(1) DEFAULT 0,
  `old_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `name`, `birthday`, `email`, `password`, `role`, `contact`, `created_at`, `is_deleted`, `old_id`) VALUES
(1, 'Admin', NULL, 'admin@example.com', '$2y$10$1z0d4IxQUB6VJOydY7FeQOdtHjY/1rzUvXzn7JW02gL7uSYJCLhzC', 'admin', NULL, '2025-12-09 16:49:01', 0, NULL),
(2, 'staff staff', NULL, 'staff@example.com', '0bfae2c02d75d51604bc51fb4ba48c42ecf8e5ad518bfbe5f88f09a7129a8f0a', 'staff', '', '2025-12-09 16:49:01', 0, NULL),
(3, 'Terisita Makaraig', '2000-01-01', 'teri@gmail.com', '$2y$10$7HloGfeyZ/44L1DNXdSQDem3ovCt9AeoL4hiGkeulCnyJFbEkdVWi', 'staff', '', '2026-02-20 10:36:51', 0, NULL),
(4, 'Jessa Gonzales', '1999-12-12', 'jessicataguil@gmail.com', '$2y$10$xrljj5y/5b4jUdZaPiDQge/Dwuz7bY6R61H1dyGy24xKLbphJECcy', 'user', '09627063218', '2026-02-23 03:14:48', 0, NULL);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `action_history`
--
ALTER TABLE `action_history`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `appointments`
--
ALTER TABLE `appointments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `appointment_history`
--
ALTER TABLE `appointment_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `appointment_id` (`appointment_id`),
  ADD KEY `appointment_history_ibfk_2` (`user_id`);

--
-- Indexes for table `available_slots`
--
ALTER TABLE `available_slots`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `slot_datetime` (`slot_datetime`);

--
-- Indexes for table `chats`
--
ALTER TABLE `chats`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `custom_slots`
--
ALTER TABLE `custom_slots`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `fixed_schedules`
--
ALTER TABLE `fixed_schedules`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `login_history`
--
ALTER TABLE `login_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `staff_id` (`staff_id`);

--
-- Indexes for table `service_availability`
--
ALTER TABLE `service_availability`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `available_date` (`available_date`,`service_type`);

--
-- Indexes for table `service_overrides`
--
ALTER TABLE `service_overrides`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_slot` (`service_type`,`day_name`,`time_slot`,`baptism_type`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `skey` (`skey`);

--
-- Indexes for table `slot_services`
--
ALTER TABLE `slot_services`
  ADD PRIMARY KEY (`id`),
  ADD KEY `slot_id` (`slot_id`);

--
-- Indexes for table `slot_trash`
--
ALTER TABLE `slot_trash`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `staff_services`
--
ALTER TABLE `staff_services`
  ADD PRIMARY KEY (`id`),
  ADD KEY `staff_id` (`staff_id`);

--
-- Indexes for table `surveys`
--
ALTER TABLE `surveys`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `transactions`
--
ALTER TABLE `transactions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `appointment_id` (`appointment_id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `action_history`
--
ALTER TABLE `action_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=148;

--
-- AUTO_INCREMENT for table `appointments`
--
ALTER TABLE `appointments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10274;

--
-- AUTO_INCREMENT for table `appointment_history`
--
ALTER TABLE `appointment_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `available_slots`
--
ALTER TABLE `available_slots`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=57;

--
-- AUTO_INCREMENT for table `chats`
--
ALTER TABLE `chats`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `custom_slots`
--
ALTER TABLE `custom_slots`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `fixed_schedules`
--
ALTER TABLE `fixed_schedules`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `login_history`
--
ALTER TABLE `login_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=37;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=70;

--
-- AUTO_INCREMENT for table `service_availability`
--
ALTER TABLE `service_availability`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `service_overrides`
--
ALTER TABLE `service_overrides`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `settings`
--
ALTER TABLE `settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=48;

--
-- AUTO_INCREMENT for table `slot_services`
--
ALTER TABLE `slot_services`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=33;

--
-- AUTO_INCREMENT for table `slot_trash`
--
ALTER TABLE `slot_trash`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=25;

--
-- AUTO_INCREMENT for table `staff_services`
--
ALTER TABLE `staff_services`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `surveys`
--
ALTER TABLE `surveys`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=15;

--
-- AUTO_INCREMENT for table `transactions`
--
ALTER TABLE `transactions`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `appointment_history`
--
ALTER TABLE `appointment_history`
  ADD CONSTRAINT `appointment_history_ibfk_1` FOREIGN KEY (`appointment_id`) REFERENCES `appointments` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `slot_services`
--
ALTER TABLE `slot_services`
  ADD CONSTRAINT `slot_services_ibfk_1` FOREIGN KEY (`slot_id`) REFERENCES `available_slots` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
