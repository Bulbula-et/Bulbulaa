-- ============================================================================
-- BULBULA.ET — BROKER LISTING PLATFORM SEED (V1 pilot, classifieds model)
--
-- Item families are expressed by the controlled category tree:
--   Property / Vehicles / Home & Equipment / Land & Plots
-- Each category declares its attribute profile; listings inherit it.
--
-- Includes live inventory plus SOLD and RENTED records so the archive,
-- timeline and retention behaviour are demonstrable out of the box.
-- Always pin the client connection charset.
-- ============================================================================
SET NAMES utf8mb4;

-- 1. System Readiness & Decision Gates
INSERT INTO system_gates (gate_key, decision_ref, is_enabled, config_json) VALUES
('D_39_PAID_CAMPAIGNS_ENABLED', 'D-39', 1, '{"note":"Enabled for pilot preview; requires commercial sign-off before invoicing"}'),
('D_40_LAUNCH_AREA_BOUNDARY',   'D-40', 1, '{"launch_area_slug":"bole-bulbula","sub_city":"Bole"}'),
('D_45_STAFF_2FA_REQUIRED',     'D-45', 1, '{"require_totp_for_admin":true}'),
('D_31_OPERATIONAL_PILOT',      'D-31', 1, '{"pilot_target_listings":200}')
ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP;

-- 2. Staff Users (Operator + Administrators — Gate D-45)
-- Dev password hash corresponds to "BulbulaStaff2026!" (Bcrypt, unique salt per account)
INSERT INTO staff_users (id, email, full_name, role, password_hash, totp_enabled, is_active) VALUES
(1, 'admin@bulbula.et',    'Dawit Tadesse (Admin)',  'ADMINISTRATOR', '$2y$10$5kFdREeNtbnrkXeOVwiqlu25LbRXRBx2AMzy5vuVFSQMzyFVW.1ky', 1, 1),
(2, 'operator@bulbula.et', 'Meron Alemu (Operator)', 'OPERATOR',      '$2y$10$SV0CCrhUjXJmz1EVDQMIFOALdl0lXvN.6HB/5bhbRIb1dtKgyaETq', 1, 1),
(3, 'qc@bulbula.et',       'Yonas Bekele (QC Lead)', 'ADMINISTRATOR', '$2y$10$fUNDZZbuxYFtlFxGDlYjQ.NIZUVey9s4Ba/X6msCG3ZtQrLRAIbu2', 1, 1)
ON DUPLICATE KEY UPDATE full_name = VALUES(full_name);

-- 3. Controlled Taxonomy — item families (level 1) and specific categories (level 2)
--    listing_profile decides which attribute fields a listing exposes.
INSERT INTO categories (id, parent_id, depth_level, slug, name_en, name_am, description_en, icon_key, display_order, is_active, listing_profile) VALUES
(1,  NULL, 1, 'property',            'Property',                 'ቤት እና ንብረት',        'Houses, apartments, villas and commercial space for sale or rent.', 'home', 1, 1, 'PROPERTY'),
(2,  NULL, 1, 'vehicles',            'Vehicles',                 'ተሽከርካሪዎች',          'Cars, trucks, buses and motorcycles for sale or rent.', 'car', 2, 1, 'VEHICLE'),
(3,  NULL, 1, 'home-equipment',      'Home & Equipment',         'የቤት እቃ እና መሳሪያ',     'Appliances, furniture and equipment offered by brokers.', 'package', 3, 1, 'GENERIC'),
(4,  NULL, 1, 'land-plots',          'Land & Plots',             'መሬት እና ቦታ',           'Residential and commercial land with verified location records.', 'map', 4, 1, 'LAND'),
(11, 1, 2, 'houses-for-sale',        'Houses for Sale',          'ለሽያጭ ቤቶች',           'Family houses and villas offered for sale.', 'home', 1, 1, 'PROPERTY'),
(12, 1, 2, 'apartments-for-rent',    'Apartments for Rent',      'ለኪራይ አፓርታማዎች',       'Studios, one- to four-bedroom apartments for rent.', 'building', 2, 1, 'PROPERTY'),
(13, 1, 2, 'commercial-space',       'Commercial Space',         'የንግድ ቦታ',             'Shops, offices and warehouses for rent or sale.', 'store', 3, 1, 'PROPERTY'),
(21, 2, 2, 'cars-for-sale',          'Cars for Sale',            'ለሽያጭ መኪኖች',           'Passenger cars offered for sale with mileage and model year.', 'car', 1, 1, 'VEHICLE'),
(22, 2, 2, 'cars-for-rent',          'Cars for Rent',            'ለኪራይ መኪኖች',            'Cars available for daily, weekly or monthly hire.', 'key', 2, 1, 'VEHICLE'),
(23, 2, 2, 'trucks-buses',           'Trucks & Buses',           'ጭነት ላይ እና አውቶቡሶች',    'Commercial trucks, minibuses and pickups.', 'truck', 3, 1, 'VEHICLE'),
(31, 3, 2, 'appliances-furniture',   'Appliances & Furniture',   'ኤሌክትሪክ እቃ እና የቤት እቃ', 'Refrigerators, sofas and household items from brokers.', 'package', 1, 1, 'GENERIC'),
(32, 3, 2, 'tools-equipment',        'Tools & Equipment',        'መሳሪያዎች',              'Construction and workshop equipment.', 'wrench', 2, 1, 'GENERIC'),
(41, 4, 2, 'residential-land',       'Residential Land',         'የመኖሪያ መሬት',           'Plots suitable for residential construction.', 'map', 1, 1, 'LAND'),
(42, 4, 2, 'commercial-land',        'Commercial Land',          'የንግድ መሬት',             'Plots zoned or suitable for commercial use.', 'map', 2, 1, 'LAND')
ON DUPLICATE KEY UPDATE name_en = VALUES(name_en), listing_profile = VALUES(listing_profile);

INSERT INTO category_aliases (category_id, alias_term, language_code) VALUES
(1, 'real estate', 'en'), (1, 'ቤት', 'am'),
(11, 'house', 'en'), (11, 'villa', 'en'), (11, 'home for sale', 'en'),
(12, 'apartment', 'en'), (12, 'flat', 'en'), (12, 'rent', 'en'), (12, 'አፓርታማ', 'am'),
(13, 'shop', 'en'), (13, 'office', 'en'), (13, 'warehouse', 'en'),
(2, 'car', 'en'), (2, 'automobile', 'en'), (2, 'መኪና', 'am'),
(21, 'car for sale', 'en'), (21, 'used car', 'en'), (22, 'car hire', 'en'), (22, 'car rental', 'en'),
(41, 'land', 'en'), (41, 'plot', 'en'), (41, 'መሬት', 'am'), (42, 'commercial plot', 'en'),
(31, 'fridge', 'en'), (31, 'sofa', 'en'), (32, 'generator', 'en')
ON DUPLICATE KEY UPDATE language_code = VALUES(language_code);

-- 4. Controlled Areas (Bole, Addis Ababa)
INSERT INTO areas (id, slug, name_en, name_am, sub_city_en, sub_city_am, center_latitude, center_longitude, is_launch_area, is_active, display_order) VALUES
(1, 'bole-bulbula',       'Bole Bulbula',             'ቦሌ ቡልቡላ',             'Bole', 'ቦሌ', 8.9538000, 38.7892000, 1, 1, 1),
(2, 'bulbula-93-mazoria', 'Bulbula 93 Mazoria',       'ቡልቡላ 93 ማዞሪያ',        'Bole', 'ቦሌ', 8.9482000, 38.7915000, 1, 1, 2),
(3, 'bulbula-mariam',     'Bulbula St. Mary (Mariam)','ቡልቡላ ማርያም አካባቢ',      'Bole', 'ቦሌ', 8.9574000, 38.7861000, 1, 1, 3),
(4, 'bulbula-condominium','Bulbula Condominium',      'ቡልቡላ ኮንዶሚኒየም',        'Bole', 'ቦሌ', 8.9441000, 38.7948000, 1, 1, 4)
ON DUPLICATE KEY UPDATE name_en = VALUES(name_en);

INSERT INTO area_aliases (area_id, alias_term, language_code) VALUES
(1, 'bulbula', 'en'), (1, 'ቡልቡላ', 'am'),
(2, '93 mazoria', 'translit'), (2, '93 ማዞሪያ', 'am'),
(3, 'mariam', 'translit'), (3, 'bulbula mariam', 'en'),
(4, 'condominium', 'en'), (4, 'ኮንዶሚኒየም', 'am')
ON DUPLICATE KEY UPDATE language_code = VALUES(language_code);

-- 5. Brokers / agencies (the party that owns or is mandated to list inventory)
INSERT INTO businesses (id, slug, name_en, name_am, primary_category_id, brand_summary_en, brand_description_en, website_url, lifecycle_status, created_by_staff_id) VALUES
(1, 'bulbula-homes-properties', 'Bulbula Homes & Properties', 'ቡልቡላ ቤቶች እና ንብረት', 12, 'Residential rentals and sales around Bole Bulbula since 2019.', 'Handles apartments, villas and commercial space with signed mandates from owners, viewings arranged within 24 hours.', NULL, 'PUBLISHED', 2),
(2, 'sheger-auto-gallery',      'Sheger Auto Gallery',        'ሸገር አውቶ ጋለሪ',        21, 'Used cars and rental fleet sourced from verified owners.', 'Inspects every vehicle, records mileage and service history, and keeps cars available for viewing at 93 Mazoria.', NULL, 'PUBLISHED', 2),
(3, 'abay-land-realty',         'Abay Land & Realty',         'አባይ መሬት እና ሪልቲ',      41, 'Land plots with title and boundary verification in Bole.', 'Lists residential and commercial plots only after site visit and document check.', NULL, 'PUBLISHED', 2)
ON DUPLICATE KEY UPDATE name_en = VALUES(name_en);

-- 6. Authority-to-list evidence (hard publication gate)
INSERT INTO business_permissions (id, business_id, status, rep_full_name, rep_role_title, rep_phone, rep_email, permission_method, evidence_storage_path, scope_notes, collected_by_staff_id, granted_at) VALUES
(1, 1, 'GRANTED', 'Selamawit Bekele', 'Managing Broker', '+251911230101', 'selam@bulbulahomes.et', 'SIGNED_FORM', 'permissions_private/perm_101_bulbula_homes.pdf', 'Signed mandate covering apartment and villa inventory.', 2, '2026-10-05 10:15:00'),
(2, 2, 'GRANTED', 'Yared Fikru',      'Owner',           '+251911230102', NULL,                    'RECORDED_VISIT', 'permissions_private/perm_102_sheger_auto.pdf', 'Field visit at 93 Mazoria; vehicle documents inspected.', 2, '2026-10-06 11:30:00'),
(3, 3, 'GRANTED', 'Mulugeta Assefa',  'General Manager', '+251911230103', 'mulu@abayland.et',      'SIGNED_FORM', 'permissions_private/perm_103_abay_land.pdf', 'Signed mandate for land plots in Bole sub-city.', 2, '2026-10-07 14:20:00')
ON DUPLICATE KEY UPDATE status = VALUES(status);

-- 7. Listings (branches table = one advertised item)
-- Availability: AVAILABLE / RESERVED are discoverable; SOLD / RENTED / WITHDRAWN / EXPIRED are archived.
INSERT INTO branches (
    id, business_id, active_permission_id, branch_slug, branch_name_en, branch_name_am,
    is_primary_branch, area_id, sub_city_en, address_line_en, landmark_notes_en,
    latitude, longitude, phone_primary, phone_secondary, branch_email,
    opening_hours_status, publication_status, is_verified, last_verified_at, last_verified_by_staff_id,
    published_at, published_rating_avg, published_review_count, created_by_staff_id,
    offer_type, price_amount, price_currency, price_period, price_negotiable,
    available_from, expires_at, bedrooms, bathrooms, size_sqm, furnishing,
    vehicle_year, mileage_km, transmission, fuel_type, item_condition,
    availability_status, reserved_at, closed_at, closed_by_staff_id,
    close_reason_code, close_notes, final_price_amount, final_price_currency
) VALUES
(1, 1, 1, '3-bed-apartment-bulbula', '3-bedroom apartment, Bole Bulbula', 'ባለ 3 መኝታ አፓርታማ፣ ቦሌ ቡልቡላ',
 1, 1, 'Bole', 'Bole Bulbula Main Road, Woreda 12', 'Behind Bulbula Total station, gated compound with parking',
 8.9541200, 38.7894500, '+251911230101', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-20 09:00:00', 3, '2026-11-20 09:05:00', 4.50, 2, 2,
 'RENT', 45000.00, 'ETB', 'MONTH', 1, '2026-11-01', NULL, 3, 2, 140.00, 'FURNISHED',
 NULL, NULL, NULL, NULL, NULL,
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(2, 1, 1, '5-bed-villa-bulbula', '5-bedroom villa with garden, Bulbula', 'ባለ 5 መኝታ ቪላ ከአትክልት ጋር፣ ቡልቡላ',
 0, 2, 'Bole', 'Bulbula 93 Mazoria, access from Ring Road', 'Opposite the Mazoria commercial row, private gate',
 8.9487000, 38.7919000, '+251911230101', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-18 15:00:00', 3, '2026-11-18 15:10:00', NULL, 0, 2,
 'SALE', 18500000.00, 'ETB', 'ONE_TIME', 0, NULL, NULL, 5, 4, 420.00, 'SEMI',
 NULL, NULL, NULL, NULL, NULL,
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(3, 1, 1, '2-bed-apartment-mariam', '2-bedroom apartment near St. Mary', 'ባለ 2 መኝታ አፓርታማ ማርያም አጠገብ',
 0, 3, 'Bole', 'Bulbula St. Mary Road, Woreda 12', 'Two minutes from St. Mary Church',
 8.9571000, 38.7864000, '+251911230101', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-21 11:00:00', 3, '2026-11-21 11:05:00', NULL, 0, 2,
 'RENT', 28000.00, 'ETB', 'MONTH', 1, '2026-12-01', NULL, 2, 1, 92.00, 'UNFURNISHED',
 NULL, NULL, NULL, NULL, NULL,
 'RESERVED', '2026-11-25 10:00:00', NULL, NULL, NULL, NULL, NULL, NULL),
(4, 2, 2, 'toyota-vitz-2015', 'Toyota Vitz 2015, automatic', 'ቶዮታ ቪትዝ 2015፣ አውቶማቲክ',
 1, 2, 'Bole', '93 Mazoria, Sheger Auto yard', 'White yard with blue gate, next to the tyre shop',
 8.9480000, 38.7912000, '+251911230102', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-19 10:00:00', 3, '2026-11-19 10:05:00', 4.00, 1, 2,
 'SALE', 1450000.00, 'ETB', 'ONE_TIME', 1, NULL, NULL, NULL, NULL, NULL, NULL,
 2015, 98000, 'AUTOMATIC', 'PETROL', 'USED',
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(5, 2, 2, 'toyota-corolla-2018-rent', 'Toyota Corolla 2018 for monthly hire', 'ቶዮታ ኮሮላ 2018 ለወርሃዊ ኪራይ',
 0, 1, 'Bole', 'Bole Bulbula Main Road, delivery arranged', 'Delivery to the tenant address inside Bole',
 8.9535000, 38.7890000, '+251911230102', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-22 09:30:00', 3, '2026-11-22 09:35:00', NULL, 0, 2,
 'RENT', 65000.00, 'ETB', 'MONTH', 0, '2026-11-25', NULL, NULL, NULL, NULL, NULL,
 2018, 54000, 'AUTOMATIC', 'PETROL', 'USED',
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(6, 2, 2, 'suzuki-dzire-2016-sold', 'Suzuki Dzire 2016 (sold record)', 'ሱዙኪ ዲዚሬ 2016 (የተሸጠ መዝገብ)',
 0, 2, 'Bole', '93 Mazoria, Sheger Auto yard', 'Archived sale — retained for the broker record',
 8.9480000, 38.7912000, '+251911230102', NULL, NULL,
 'BY_APPOINTMENT', 'UNPUBLISHED', 0, NULL, NULL, '2026-10-28 12:00:00', NULL, 0, 2,
 'SALE', 1180000.00, 'ETB', 'ONE_TIME', 1, NULL, NULL, NULL, NULL, NULL, NULL,
 2016, 121000, 'MANUAL', 'PETROL', 'USED',
 'SOLD', NULL, '2026-11-12 16:40:00', 2, 'OWNER_SOLD', 'Sold to a walk-in buyer after two viewings.', 1150000.00, 'ETB'),
(7, 3, 3, 'residential-plot-500sqm', '500 m² residential plot, Bulbula', '500 ካሬ ሜትር የመኖሪያ ቦታ፣ ቡልቡላ',
 1, 4, 'Bole', 'Bulbula Condominium area, block 4', 'Corner plot with access road on two sides',
 8.9443000, 38.7946000, '+251911230103', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-17 14:00:00', 3, '2026-11-17 14:05:00', NULL, 0, 2,
 'SALE', 9000000.00, 'ETB', 'ONE_TIME', 1, NULL, NULL, NULL, NULL, 500.00, NULL,
 NULL, NULL, NULL, NULL, NULL,
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(8, 1, 1, 'shop-for-rent-mazoria', 'Ground-floor shop for rent, 93 Mazoria', 'የመሬት ፎቅ ሱቅ ለኪራይ፣ 93 ማዞሪያ',
 0, 2, 'Bole', 'Bulbula 93 Mazoria, main asphalt', 'High foot-traffic frontage beside the pharmacy row',
 8.9485000, 38.7916000, '+251911230101', NULL, NULL,
 'BY_APPOINTMENT', 'PUBLISHED', 1, '2026-11-23 08:45:00', 3, '2026-11-23 08:50:00', NULL, 0, 2,
 'RENT', 85000.00, 'ETB', 'MONTH', 1, '2026-12-15', NULL, NULL, NULL, 75.00, NULL,
 NULL, NULL, NULL, NULL, NULL,
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(9, 2, 2, 'hyundai-tucson-2019-rented', 'Hyundai Tucson 2019 (rented record)', 'ሃዩንዳይ ቱክሶን 2019 (የተከራየ መዝገብ)',
 0, 1, 'Bole', 'Bole Bulbula Main Road, fleet handover point', 'Archived rental — retained for the broker record',
 8.9535000, 38.7890000, '+251911230102', NULL, NULL,
 'BY_APPOINTMENT', 'UNPUBLISHED', 0, NULL, NULL, '2026-10-30 09:00:00', NULL, 0, 2,
 'RENT', 78000.00, 'ETB', 'MONTH', 0, '2026-10-30', NULL, NULL, NULL, NULL, NULL,
 2019, 39000, 'AUTOMATIC', 'DIESEL', 'USED',
 'RENTED', NULL, '2026-11-20 13:15:00', 2, 'OWNER_RENTED', 'Six-month corporate lease signed.', 72000.00, 'ETB'),
(10, 1, 1, 'studio-draft-condominium', 'Studio apartment (draft, awaiting photo)', 'ስቱዲዮ አፓርታማ (ረቂቅ)',
 0, 4, 'Bole', 'Bulbula Condominium, block 7', 'Draft entered from a phone call; photo pending',
 8.9441000, 38.7948000, '+251911230101', NULL, NULL,
 'BY_APPOINTMENT', 'DRAFT', 0, NULL, NULL, NULL, NULL, 0, 2,
 'RENT', 18000.00, 'ETB', 'MONTH', 0, '2026-12-20', NULL, 1, 1, 48.00, 'SEMI',
 NULL, NULL, NULL, NULL, NULL,
 'AVAILABLE', NULL, NULL, NULL, NULL, NULL, NULL, NULL)
ON DUPLICATE KEY UPDATE branch_name_en = VALUES(branch_name_en);

-- 8. Quality-control history for the live listings (hard gate satisfied)
INSERT INTO verification_reviews (id, branch_id, permission_id, submitted_by_staff_id, reviewed_by_staff_id, outcome, checklist_json, reviewer_notes) VALUES
(1, 1, 1, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Mandate, photos and monthly price confirmed with the broker.'),
(2, 2, 1, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Sale price and plot details verified against the owner mandate.'),
(3, 3, 1, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Rent and furnishing state confirmed.'),
(4, 4, 2, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Mileage and model year checked against the logbook.'),
(5, 5, 2, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Monthly hire rate and insurance scope confirmed.'),
(6, 6, 2, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Approved before sale; record preserved after conclusion.'),
(7, 7, 3, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Title deed reference and boundary inspected on site.'),
(8, 8, 1, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Shop size and frontage verified.'),
(9, 9, 2, 2, 3, 'PASSED', '{"permission_verified":true,"coordinates_checked":true,"category_checked":true,"price_terms_checked":true}', 'Approved before rental; record preserved after conclusion.')
ON DUPLICATE KEY UPDATE outcome = VALUES(outcome);

-- 9. Listing timeline — proves sold and rented records keep their history
INSERT INTO listing_status_history (branch_id, event_type, from_publication_status, to_publication_status, from_availability_status, to_availability_status, price_amount, price_currency, actor_type, actor_id, reason_code, notes, created_at) VALUES
(1, 'CREATED', NULL, 'PENDING_QC', NULL, 'AVAILABLE', 45000.00, 'ETB', 'STAFF', 2, NULL, 'Listing recorded with authority evidence and queued for quality control.', '2026-11-20 08:40:00'),
(1, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Mandate, photos and monthly price confirmed with the broker.', '2026-11-20 09:05:00'),
(2, 'CREATED', NULL, 'PENDING_QC', NULL, 'AVAILABLE', 18500000.00, 'ETB', 'STAFF', 2, NULL, 'Listing recorded with authority evidence and queued for quality control.', '2026-11-18 14:30:00'),
(2, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Sale price and plot details verified.', '2026-11-18 15:10:00'),
(3, 'CREATED', NULL, 'PENDING_QC', NULL, 'AVAILABLE', 28000.00, 'ETB', 'STAFF', 2, NULL, 'Listing recorded with authority evidence and queued for quality control.', '2026-11-21 10:30:00'),
(3, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Rent and furnishing state confirmed.', '2026-11-21 11:05:00'),
(3, 'RESERVED', 'PUBLISHED', 'PUBLISHED', 'AVAILABLE', 'RESERVED', NULL, NULL, 'STAFF', 2, NULL, 'Deposit received; holding the unit for the applicant.', '2026-11-25 10:00:00'),
(4, 'CREATED', NULL, 'PENDING_QC', NULL, 'AVAILABLE', 1450000.00, 'ETB', 'STAFF', 2, NULL, 'Listing recorded with authority evidence and queued for quality control.', '2026-11-19 09:30:00'),
(4, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Mileage and model year checked against the logbook.', '2026-11-19 10:05:00'),
(6, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Approved before sale.', '2026-10-28 12:10:00'),
(6, 'SOLD', 'PUBLISHED', 'UNPUBLISHED', 'AVAILABLE', 'SOLD', 1150000.00, 'ETB', 'STAFF', 2, 'OWNER_SOLD', 'Sold to a walk-in buyer after two viewings.', '2026-11-12 16:40:00'),
(9, 'QC_PASSED', 'PENDING_QC', 'PUBLISHED', 'AVAILABLE', 'AVAILABLE', NULL, NULL, 'STAFF', 3, NULL, 'Approved before rental.', '2026-10-30 09:10:00'),
(9, 'RENTED', 'PUBLISHED', 'UNPUBLISHED', 'AVAILABLE', 'RENTED', 72000.00, 'ETB', 'STAFF', 2, 'OWNER_RENTED', 'Six-month corporate lease signed.', '2026-11-20 13:15:00');

-- 10. Customers and reviews of listings
INSERT INTO customers (id, email, display_name, account_status, email_verified_at, last_active_surface) VALUES
(1, 'selam.customer@example.com', 'Selam Tesfaye', 'ACTIVE', '2026-10-01 09:00:00', 'WEB'),
(2, 'hanna.customer@example.com', 'Hanna Girma', 'ACTIVE', '2026-10-02 10:00:00', 'TELEGRAM_MINI_APP')
ON DUPLICATE KEY UPDATE display_name = VALUES(display_name);

INSERT INTO reviews (id, branch_id, customer_id, rating, review_text, status, edit_count, first_submitted_at, moderated_by_staff_id, moderated_at, moderation_reason_code) VALUES
(1, 1, 1, 5, 'Viewed the flat twice; the broker answered every question about the water tank and parking.', 'PUBLISHED', 0, '2026-11-21 18:00:00', 3, '2026-11-22 09:00:00', 'POLICY_COMPLIANT'),
(2, 1, 2, 4, 'Good location and honest description. Viewing was arranged the same day.', 'PUBLISHED', 0, '2026-11-23 12:00:00', 3, '2026-11-24 09:00:00', 'POLICY_COMPLIANT')
ON DUPLICATE KEY UPDATE rating = VALUES(rating);

-- 11. One active sponsored placement (kept clearly separate from organic results)
INSERT INTO sponsorship_campaigns (
    id, campaign_code, business_id, branch_id, placement_format, target_category_id,
    package_name, agreed_price_etb, starts_at, ends_at, status,
    created_by_staff_id, approved_by_admin_id, approved_at
) VALUES
(1, 'SP-202611-101', 1, 2, 'HOMEPAGE_PROMOTION', NULL,
 'Homepage spotlight — villa listing', 3500.00, '2026-11-20 00:00:00', '2026-12-31 23:59:59', 'ACTIVE',
 2, 1, '2026-11-20 08:00:00')
ON DUPLICATE KEY UPDATE status = VALUES(status);
