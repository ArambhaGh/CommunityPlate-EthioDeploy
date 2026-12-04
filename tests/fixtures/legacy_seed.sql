INSERT INTO admins (id, username, password_hash) VALUES (1, 'admin', '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ0123');
INSERT INTO donors (id, business_name, contact_email, password_hash, address, latitude, longitude, phone) VALUES
 (1, 'Vidyarthi Bhavan', 'vb@example.com', 'x', 'Gandhi Bazaar, Basavanagudi, Bengaluru', 12.94310000, 77.57250000, '+91 80 2667 7588'),
 (2, 'Third Wave Bakery', 'twb@example.com', 'x', 'Indiranagar, Bengaluru', 12.97840000, 77.64080000, NULL),
 (3, 'Unpinned Caterers', 'uc@example.com', 'x', 'Address without coordinates', NULL, NULL, NULL);
INSERT INTO recipients (id, display_name, email, password_hash, dietary_preferences) VALUES
 (1, 'Asha Foundation', 'asha@example.com', 'x', 'vegetarian only'),
 (2, 'Seva Kitchen', 'seva@example.com', 'x', NULL);
INSERT INTO donations (id, donor_id, description, pickup_instructions, pickup_start_time, pickup_end_time, status, quantity, is_vegetarian, is_vegan, is_Non_Veg, contains_nuts, is_recurring, recurrence_pattern) VALUES
 (1, 1, 'Masala dosa and idli, 40 plates', 'Back door', '2026-10-01 18:00:00', '2026-10-01 21:00:00', 'expired', 'Serves 40', 1, 0, 0, 0, 0, NULL),
 (2, 1, 'Veg biryani', NULL, '2026-10-20 18:00:00', '2026-10-20 21:00:00', 'approved', '25 boxes', 1, 0, 0, 0, 1, 'weekly'),
 (3, 2, 'Assorted bread and pastries', 'Ask for manager', '2026-10-20 20:00:00', '2026-10-20 22:00:00', 'pending', 'Serves 10-15 people', 1, 0, 0, 1, 0, NULL),
 (4, 2, 'Chicken sandwiches', NULL, '2026-10-02 12:00:00', '2026-10-02 14:00:00', 'denied', '30', 0, 0, 1, 0, 0, NULL),
 (5, 3, 'Mixed meal trays (veg and non-veg)', NULL, '2026-10-21 12:00:00', '2026-10-21 15:00:00', 'approved', '60 trays', 1, 0, 1, 0, 0, NULL),
 (6, 1, 'Vegan salad bowls', NULL, '2026-10-22 12:00:00', '2026-10-22 14:00:00', 'approved', '20 bowls', 1, 1, 0, 0, 0, NULL),
 (7, 2, 'Unlabelled leftovers', NULL, '2026-10-22 12:00:00', '2026-10-22 14:00:00', 'pending', 'some', 0, 0, 0, 0, 0, NULL);
INSERT INTO reservations (id, donation_id, recipient_id, portion_size, status) VALUES (1, 2, 1, '10', 'reserved');
INSERT INTO feedback (id, donation_id, recipient_id, rating, comment) VALUES (1, 1, 1, 5, 'Fresh and plentiful');
INSERT INTO flags (id, reporter_type, reporter_id, flagged_type, flagged_id, reason, status) VALUES (1, 'anonymous', NULL, 'donation', 5, 'Label says vegetarian but contains meat', 'pending');
INSERT INTO volunteers (id, name, email, phone, available_days, has_vehicle) VALUES (1, 'Ravi K', 'ravi@example.com', '9000000000', 'Sat,Sun', 1);
INSERT INTO volunteer_shifts (id, volunteer_id, shift_date, shift_start_time, shift_end_time) VALUES (1, 1, '2026-10-24', '09:00:00', '12:00:00');
