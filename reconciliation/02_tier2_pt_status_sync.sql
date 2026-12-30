-- =====================================================================
-- Stage 2 (Tier 2) — Existing process_tracker Row Exact Match (No Single-Invoice TX)
-- Generated: 2026-12-29 from u416162286_mdash_test2 (1).sql
-- Invoices: 750 ($241,411.05)
-- Includes: Existing PT rows (SENT/Pending/EMAILED) matching exact pharmacy + exact amount
--           + valid date, where BOTH mgp_maintracker & erp_invoices show PAID (or single PAID source).
-- Review 00_reconciliation_review.csv (filter tier=TIER_2) before running.
-- ALWAYS take a full DB backup before running in production.
-- Idempotent: guarded by status/NULL/idempotency_key checks.
-- =====================================================================

SET NAMES utf8mb4;
START TRANSACTION;

UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 5, `erp_invoice_id` = 5243 WHERE `proc_trackerid` = 2592 AND `status` = 'SENT'; -- #CINV-6601 ($182.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 182.40, `balance_due` = 0.00, `customerID` = 5 WHERE `mgptracker_id` = 3148 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 397, `erp_invoice_id` = 3033 WHERE `proc_trackerid` = 4789 AND `status` = 'SENT'; -- #CINV-8893 ($237.77)
UPDATE `mgp_maintracker` SET `amount_paid` = 237.77, `balance_due` = 0.00, `customerID` = 397 WHERE `mgptracker_id` = 5361 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 397, `erp_invoice_id` = 4797 WHERE `proc_trackerid` = 3018 AND `status` = 'SENT'; -- #CINV-7064 ($178.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 178.76, `balance_due` = 0.00, `customerID` = 397 WHERE `mgptracker_id` = 3594 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 397, `erp_invoice_id` = 5942 WHERE `proc_trackerid` = 1673 AND `status` = 'Pending'; -- #CINV-5883 ($216.21)
UPDATE `mgp_maintracker` SET `amount_paid` = 216.21, `balance_due` = 0.00, `customerID` = 397 WHERE `mgptracker_id` = 2448 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 408, `erp_invoice_id` = 2813 WHERE `proc_trackerid` = 5099 AND `status` = 'SENT'; -- #CINV-9114 ($208.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 208.40, `balance_due` = 0.00, `customerID` = 408 WHERE `mgptracker_id` = 5580 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 408, `erp_invoice_id` = 4354 WHERE `proc_trackerid` = 3490 AND `status` = 'Pending'; -- #CINV-7519 ($359.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 359.20, `balance_due` = 0.00, `customerID` = 408 WHERE `mgptracker_id` = 4037 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 408, `erp_invoice_id` = 6049 WHERE `proc_trackerid` = 1711 AND `status` = 'Pending'; -- #CINV-5770 ($735.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 735.20, `balance_due` = 0.00, `customerID` = 408 WHERE `mgptracker_id` = 2340 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 573, `erp_invoice_id` = 2649 WHERE `proc_trackerid` = 5112 AND `status` = 'SENT'; -- #CINV-9284 ($112.37)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.37, `balance_due` = 0.00, `customerID` = 573 WHERE `mgptracker_id` = 5744 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 573, `erp_invoice_id` = 3903 WHERE `proc_trackerid` = 3859 AND `status` = 'SENT'; -- #CINV-7979 ($124.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 124.95, `balance_due` = 0.00, `customerID` = 573 WHERE `mgptracker_id` = 4489 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 573, `erp_invoice_id` = 5228 WHERE `proc_trackerid` = 2591 AND `status` = 'SENT'; -- #CINV-6616 ($123.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 123.85, `balance_due` = 0.00, `customerID` = 573 WHERE `mgptracker_id` = 3163 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 532, `erp_invoice_id` = 5562 WHERE `proc_trackerid` = 2712 AND `status` = 'SENT'; -- #CINV-6270 ($125.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.10, `balance_due` = 0.00, `customerID` = 532 WHERE `mgptracker_id` = 2828 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5910 WHERE `proc_trackerid` = 1712 AND `status` = 'Pending'; -- #CINV-5915 ($358.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 358.65, `balance_due` = 0.00, `customerID` = 859 WHERE `mgptracker_id` = 2480 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 858, `erp_invoice_id` = 5158 WHERE `proc_trackerid` = 2593 AND `status` = 'SENT'; -- #CINV-6688 ($173.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 173.50, `balance_due` = 0.00, `customerID` = 858 WHERE `mgptracker_id` = 3233 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 858, `erp_invoice_id` = 6929 WHERE `proc_trackerid` = 658 AND `status` = 'Pending'; -- #CINV-4876 ($125.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.40, `balance_due` = 0.00, `customerID` = 858 WHERE `mgptracker_id` = 1460 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 858, `erp_invoice_id` = 7004, `pharmacy_name` = 'A&G PHARMACY' WHERE `proc_trackerid` = 657 AND `status` = 'Pending'; -- #CINV4800 ($227.84)
UPDATE `mgp_maintracker` SET `amount_paid` = 227.84, `balance_due` = 0.00, `customerID` = 858 WHERE `mgptracker_id` = 1385 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 708, `erp_invoice_id` = 4148 WHERE `proc_trackerid` = 3500 AND `status` = 'SENT'; -- #CINV-7731 ($110.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 110.47, `balance_due` = 0.00, `customerID` = 708 WHERE `mgptracker_id` = 4244 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 106, `erp_invoice_id` = 5540 WHERE `proc_trackerid` = 2273 AND `status` = 'SENT'; -- #CINV-6292 ($327.37)
UPDATE `mgp_maintracker` SET `amount_paid` = 327.37, `balance_due` = 0.00, `customerID` = 106 WHERE `mgptracker_id` = 2850 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 336, `erp_invoice_id` = 5985 WHERE `proc_trackerid` = 1737 AND `status` = 'Pending'; -- #CINV-5840 ($123.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 123.10, `balance_due` = 0.00, `customerID` = 336 WHERE `mgptracker_id` = 2404 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 336, `erp_invoice_id` = 6657 WHERE `proc_trackerid` = 984 AND `status` = 'Pending'; -- #CINV-5146 ($129.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.80, `balance_due` = 0.00, `customerID` = 336 WHERE `mgptracker_id` = 1730 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 849, `erp_invoice_id` = 2698, `pharmacy_name` = 'ABC PHARMACY - RANCHO' WHERE `proc_trackerid` = 5075 AND `status` = 'SENT'; -- #CINV-9233 ($327.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 327.85, `balance_due` = 0.00, `customerID` = 849 WHERE `mgptracker_id` = 5695 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 861, `erp_invoice_id` = 2872, `pharmacy_name` = 'ABC PHARMACY - RIVERSIDE' WHERE `proc_trackerid` = 5088 AND `status` = 'SENT'; -- #CINV-9055 ($407.07)
UPDATE `mgp_maintracker` SET `amount_paid` = 407.07, `balance_due` = 0.00, `customerID` = 861 WHERE `mgptracker_id` = 5522 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 245, `erp_invoice_id` = 2796 WHERE `proc_trackerid` = 5136 AND `status` = 'SENT'; -- #CINV-9161 ($205.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.88, `balance_due` = 0.00, `customerID` = 245 WHERE `mgptracker_id` = 5597 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 245, `erp_invoice_id` = 3921 WHERE `proc_trackerid` = 3860 AND `status` = 'SENT'; -- #CINV-7961 ($190.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 190.86, `balance_due` = 0.00, `customerID` = 245 WHERE `mgptracker_id` = 4471 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 245, `erp_invoice_id` = 6324 WHERE `proc_trackerid` = 1317 AND `status` = 'Pending'; -- #CINV-5485 ($245.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 245.75, `balance_due` = 0.00, `customerID` = 245 WHERE `mgptracker_id` = 2065 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 245, `erp_invoice_id` = 6625 WHERE `proc_trackerid` = 990 AND `status` = 'Pending'; -- #CINV-5177 ($116.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 116.65, `balance_due` = 0.00, `customerID` = 245 WHERE `mgptracker_id` = 1762 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 815, `erp_invoice_id` = 2958 WHERE `proc_trackerid` = 4824 AND `status` = 'SENT'; -- #CINV-8968 ($790.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 790.40, `balance_due` = 0.00, `customerID` = 815 WHERE `mgptracker_id` = 5436 AND `credit_applied` = 0.00;
UPDATE `erp_invoices` SET `customer_id` = 815 WHERE `erp_invoice_id` = 2958 AND `customer_id` = 0;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2774 WHERE `proc_trackerid` = 4916 AND `status` = 'SENT'; -- #CINV-9152 ($390.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 390.69, `balance_due` = 0.00 WHERE `mgptracker_id` = 5619 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 592, `erp_invoice_id` = 3760 WHERE `proc_trackerid` = 4049 AND `status` = 'SENT'; -- #CINV-8131 ($171.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 171.66, `balance_due` = 0.00, `customerID` = 592 WHERE `mgptracker_id` = 4633 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 592, `erp_invoice_id` = 3893 WHERE `proc_trackerid` = 3861 AND `status` = 'SENT'; -- #CINV-7991 ($293.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 293.65, `balance_due` = 0.00, `customerID` = 592 WHERE `mgptracker_id` = 4499 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 592, `erp_invoice_id` = 4811 WHERE `proc_trackerid` = 2952 AND `status` = 'SENT'; -- #CINV-7050 ($429.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 429.01, `balance_due` = 0.00, `customerID` = 592 WHERE `mgptracker_id` = 3580 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 199, `erp_invoice_id` = 2898 WHERE `proc_trackerid` = 5158 AND `status` = 'SENT'; -- #CINV-9031 ($455.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 455.42, `balance_due` = 0.00, `customerID` = 199 WHERE `mgptracker_id` = 5497 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 199, `erp_invoice_id` = 5585 WHERE `proc_trackerid` = 2207 AND `status` = 'SENT'; -- #CINV-6247 ($327.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 327.55, `balance_due` = 0.00, `customerID` = 199 WHERE `mgptracker_id` = 2805 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 199, `erp_invoice_id` = 6619, `pharmacy_name` = 'ACTON VALE PHARMACY' WHERE `proc_trackerid` = 1038 AND `status` = 'Pending'; -- #CINV-5183 ($439.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 439.50, `balance_due` = 0.00, `customerID` = 199 WHERE `mgptracker_id` = 1768 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 199, `erp_invoice_id` = 6829, `pharmacy_name` = 'ACTON VALE PHARMACY' WHERE `proc_trackerid` = 741 AND `status` = 'Pending'; -- #CINV-4975 ($263.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 263.75, `balance_due` = 0.00, `customerID` = 199 WHERE `mgptracker_id` = 1560 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 112, `erp_invoice_id` = 3689 WHERE `proc_trackerid` = 4008 AND `status` = 'SENT'; -- #CINV-8213 ($177.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 177.95, `balance_due` = 0.00, `customerID` = 112 WHERE `mgptracker_id` = 4704 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 107, `erp_invoice_id` = 2559 WHERE `proc_trackerid` = 5150 AND `status` = 'SENT'; -- #CINV-9360 ($236.07)
UPDATE `mgp_maintracker` SET `amount_paid` = 236.07, `balance_due` = 0.00, `customerID` = 107 WHERE `mgptracker_id` = 5829 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 107, `erp_invoice_id` = 2808 WHERE `proc_trackerid` = 5137 AND `status` = 'SENT'; -- #CINV-9119 ($374.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 374.58, `balance_due` = 0.00, `customerID` = 107 WHERE `mgptracker_id` = 5585 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 107, `erp_invoice_id` = 5884 WHERE `proc_trackerid` = 1713 AND `status` = 'Pending'; -- #CINV-5942 ($222.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 222.64, `balance_due` = 0.00, `customerID` = 107 WHERE `mgptracker_id` = 2506 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 863, `erp_invoice_id` = 5160 WHERE `proc_trackerid` = 2641 AND `status` = 'SENT'; -- #CINV-6686 ($146.77)
UPDATE `mgp_maintracker` SET `amount_paid` = 146.77, `balance_due` = 0.00, `customerID` = 863 WHERE `mgptracker_id` = 3231 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4272 WHERE `proc_trackerid` = 3349 AND `status` = 'SENT'; -- #CINV-7603 ($297.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 297.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 4119 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5352 WHERE `proc_trackerid` = 2246 AND `status` = 'SENT'; -- #CINV-6489 ($129.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.80, `balance_due` = 0.00 WHERE `mgptracker_id` = 3038 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 724, `erp_invoice_id` = 3942 WHERE `proc_trackerid` = 3862 AND `status` = 'SENT'; -- #CINV-7940 ($1263.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 1263.95, `balance_due` = 0.00, `customerID` = 724 WHERE `mgptracker_id` = 4450 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 755, `erp_invoice_id` = 2578 WHERE `proc_trackerid` = 5159 AND `status` = 'SENT'; -- #CINV-9351 ($380.17)
UPDATE `mgp_maintracker` SET `amount_paid` = 380.17, `balance_due` = 0.00, `customerID` = 755 WHERE `mgptracker_id` = 5811 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 755, `erp_invoice_id` = 2969 WHERE `proc_trackerid` = 4825 AND `status` = 'SENT'; -- #CINV-8958 ($495.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 495.86, `balance_due` = 0.00, `customerID` = 755 WHERE `mgptracker_id` = 5425 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 263, `erp_invoice_id` = 6053 WHERE `proc_trackerid` = 1714 AND `status` = 'Pending'; -- #CINV-5767 ($169.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.20, `balance_due` = 0.00, `customerID` = 263 WHERE `mgptracker_id` = 2336 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 2602, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 5138 AND `status` = 'SENT'; -- #CINV-9325 ($477.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 477.47, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 5786 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 2870, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 4826 AND `status` = 'SENT'; -- #CINV-9057 ($554.43)
UPDATE `mgp_maintracker` SET `amount_paid` = 554.43, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 5524 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 3647, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 4032 AND `status` = 'SENT'; -- #CINV-8259 ($602.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 602.30, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 4746 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 3769, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 3864 AND `status` = 'SENT'; -- #CINV-8121 ($106.97)
UPDATE `mgp_maintracker` SET `amount_paid` = 106.97, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 4624 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 3789, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 3863 AND `status` = 'SENT'; -- #CINV-8100 ($447.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 447.46, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 4604 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 5057, `pharmacy_name` = 'ANDREWS PHARMACY' WHERE `proc_trackerid` = 2596 AND `status` = 'SENT'; -- #CINV-6793 ($304.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 304.35, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 3334 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 5888 WHERE `proc_trackerid` = 1674 AND `status` = 'Pending'; -- #CINV-5937 ($519.54)
UPDATE `mgp_maintracker` SET `amount_paid` = 519.54, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 2502 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 6839 WHERE `proc_trackerid` = 682 AND `status` = 'Pending'; -- #CINV-4967 ($340.13)
UPDATE `mgp_maintracker` SET `amount_paid` = 340.13, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 1550 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 101, `erp_invoice_id` = 6933 WHERE `proc_trackerid` = 617 AND `status` = 'Pending'; -- #CINV-4871 ($412.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 412.80, `balance_due` = 0.00, `customerID` = 101 WHERE `mgptracker_id` = 1456 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 471, `erp_invoice_id` = 5306 WHERE `proc_trackerid` = 2272 AND `status` = 'SENT'; -- #CINV-6534 ($195.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.60, `balance_due` = 0.00, `customerID` = 471 WHERE `mgptracker_id` = 3084 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4494, `pharmacy_name` = 'ANGELOS PHARMACY' WHERE `proc_trackerid` = 3348 AND `status` = 'SENT'; -- #CINV-7372 ($367.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 367.65, `balance_due` = 0.00 WHERE `mgptracker_id` = 3897 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 2841 WHERE `proc_trackerid` = 5013 AND `status` = 'SENT'; -- #CINV-9089 ($515.06)
UPDATE `mgp_maintracker` SET `amount_paid` = 515.06, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 5553 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 3009 WHERE `proc_trackerid` = 4852 AND `status` = 'SENT'; -- #CINV-8916 ($406.23)
UPDATE `mgp_maintracker` SET `amount_paid` = 406.23, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 5385 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 4047 WHERE `proc_trackerid` = 3672 AND `status` = 'SENT'; -- #CINV-7835 ($489.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 489.00, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 4345 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 4296 WHERE `proc_trackerid` = 3424 AND `status` = 'SENT'; -- #CINV-7579 ($97.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 97.80, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 4095 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 4825 WHERE `proc_trackerid` = 2924 AND `status` = 'SENT'; -- #CINV-7036 ($195.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.60, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 3566 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 5065 WHERE `proc_trackerid` = 2758 AND `status` = 'SENT'; -- #CINV-6785 ($206.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 206.10, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 3326 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 571, `erp_invoice_id` = 5238 WHERE `proc_trackerid` = 2642 AND `status` = 'SENT'; -- #CINV-6606 ($206.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 206.10, `balance_due` = 0.00, `customerID` = 571 WHERE `mgptracker_id` = 3153 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 444, `erp_invoice_id` = 5183 WHERE `proc_trackerid` = 2595 AND `status` = 'SENT'; -- #CINV-6661 ($130.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.40, `balance_due` = 0.00, `customerID` = 444 WHERE `mgptracker_id` = 3208 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 444, `erp_invoice_id` = 6128 WHERE `proc_trackerid` = 1618 AND `status` = 'Pending'; -- #CINV-5691 ($138.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 138.60, `balance_due` = 0.00, `customerID` = 444 WHERE `mgptracker_id` = 2261 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 299, `erp_invoice_id` = 6345 WHERE `proc_trackerid` = 1334 AND `status` = 'Pending'; -- #CINV-5464 ($186.84)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.84, `balance_due` = 0.00, `customerID` = 299 WHERE `mgptracker_id` = 2044 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3285 WHERE `proc_trackerid` = 4728 AND `status` = 'SENT'; -- #CINV-8633 ($362.79)
UPDATE `mgp_maintracker` SET `amount_paid` = 362.79, `balance_due` = 0.00, `customerID` = 580 WHERE `mgptracker_id` = 5109 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 580, `erp_invoice_id` = 3949 WHERE `proc_trackerid` = 3897 AND `status` = 'SENT'; -- #CINV-7933 ($335.52)
UPDATE `mgp_maintracker` SET `amount_paid` = 335.52, `balance_due` = 0.00, `customerID` = 580 WHERE `mgptracker_id` = 4443 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 580, `erp_invoice_id` = 4521 WHERE `proc_trackerid` = 3350 AND `status` = 'SENT'; -- #CINV-7345 ($154.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 154.71, `balance_due` = 0.00, `customerID` = 580 WHERE `mgptracker_id` = 3870 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 580, `erp_invoice_id` = 4817 WHERE `proc_trackerid` = 2760 AND `status` = 'SENT'; -- #CINV-7044 ($97.23)
UPDATE `mgp_maintracker` SET `amount_paid` = 97.23, `balance_due` = 0.00, `customerID` = 580 WHERE `mgptracker_id` = 3574 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 580, `erp_invoice_id` = 4829 WHERE `proc_trackerid` = 2759 AND `status` = 'SENT'; -- #CINV-7032 ($237.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 237.71, `balance_due` = 0.00, `customerID` = 580 WHERE `mgptracker_id` = 3562 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4134 WHERE `proc_trackerid` = 3502 AND `status` = 'SENT'; -- #CINV-7746 ($220.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 220.95, `balance_due` = 0.00 WHERE `mgptracker_id` = 4258 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 383, `erp_invoice_id` = 2763 WHERE `proc_trackerid` = 5139 AND `status` = 'SENT'; -- #CINV-9159 ($480.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 480.04, `balance_due` = 0.00, `customerID` = 383 WHERE `mgptracker_id` = 5630 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 383, `erp_invoice_id` = 5512 WHERE `proc_trackerid` = 2274 AND `status` = 'SENT'; -- #CINV-6319 ($557.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 557.32, `balance_due` = 0.00, `customerID` = 383 WHERE `mgptracker_id` = 2878 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 383, `erp_invoice_id` = 6646, `pharmacy_name` = 'AZAAL DISCOUNT PHARMACY' WHERE `proc_trackerid` = 1040 AND `status` = 'Pending'; -- #CINV-5155 ($466.41)
UPDATE `mgp_maintracker` SET `amount_paid` = 466.41, `balance_due` = 0.00, `customerID` = 383 WHERE `mgptracker_id` = 1741 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 473, `erp_invoice_id` = 3022 WHERE `proc_trackerid` = 4920 AND `status` = 'SENT'; -- #CINV-8899 ($134.09)
UPDATE `mgp_maintracker` SET `amount_paid` = 134.09, `balance_due` = 0.00, `customerID` = 473 WHERE `mgptracker_id` = 5372 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 473, `erp_invoice_id` = 3080 WHERE `proc_trackerid` = 4919 AND `status` = 'SENT'; -- #CINV-8846 ($363.09)
UPDATE `mgp_maintracker` SET `amount_paid` = 363.09, `balance_due` = 0.00, `customerID` = 473 WHERE `mgptracker_id` = 5314 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 473, `erp_invoice_id` = 4524 WHERE `proc_trackerid` = 3351 AND `status` = 'SENT'; -- #CINV-7342 ($392.53)
UPDATE `mgp_maintracker` SET `amount_paid` = 392.53, `balance_due` = 0.00, `customerID` = 473 WHERE `mgptracker_id` = 3867 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 473, `erp_invoice_id` = 5041 WHERE `proc_trackerid` = 2761 AND `status` = 'SENT'; -- #CINV-6809 ($210.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 210.04, `balance_due` = 0.00, `customerID` = 473 WHERE `mgptracker_id` = 3350 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 473, `erp_invoice_id` = 5627 WHERE `proc_trackerid` = 1995 AND `status` = 'SENT'; -- #CINV-6201 ($324.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 324.10, `balance_due` = 0.00, `customerID` = 473 WHERE `mgptracker_id` = 2763 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 527, `erp_invoice_id` = 2735 WHERE `proc_trackerid` = 5060 AND `status` = 'SENT'; -- #CINV-9193 ($387.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 387.91, `balance_due` = 0.00, `customerID` = 527 WHERE `mgptracker_id` = 5658 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 502, `erp_invoice_id` = 5734 WHERE `proc_trackerid` = 2853 AND `status` = 'SENT'; -- #CINV-6095 ($461.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 461.40, `balance_due` = 0.00, `customerID` = 502 WHERE `mgptracker_id` = 2656 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 501, `erp_invoice_id` = 2682 WHERE `proc_trackerid` = 5101 AND `status` = 'SENT'; -- #CINV-9250 ($361.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 361.90, `balance_due` = 0.00, `customerID` = 501 WHERE `mgptracker_id` = 5711 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2675 WHERE `proc_trackerid` = 5114 AND `status` = 'SENT'; -- #CINV-9263 ($809.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 809.58, `balance_due` = 0.00, `customerID` = 288 WHERE `mgptracker_id` = 5718 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 288, `erp_invoice_id` = 4843 WHERE `proc_trackerid` = 2762 AND `status` = 'SENT'; -- #CINV-7011 ($272.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 272.60, `balance_due` = 0.00, `customerID` = 288 WHERE `mgptracker_id` = 3548 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 282, `erp_invoice_id` = 4969 WHERE `proc_trackerid` = 2763 AND `status` = 'SENT'; -- #CINV-6882 ($150.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 150.00, `balance_due` = 0.00, `customerID` = 282 WHERE `mgptracker_id` = 3422 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 189, `erp_invoice_id` = 5483 WHERE `proc_trackerid` = 2234 AND `status` = 'Pending'; -- #CINV-6350 ($1861.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 1861.40, `balance_due` = 0.00, `customerID` = 189 WHERE `mgptracker_id` = 2907 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 189, `erp_invoice_id` = 6525 WHERE `proc_trackerid` = 1335 AND `status` = 'Pending'; -- #CINV-5279 ($1039.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 1039.20, `balance_due` = 0.00, `customerID` = 189 WHERE `mgptracker_id` = 1864 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 189, `erp_invoice_id` = 6700 WHERE `proc_trackerid` = 1066 AND `status` = 'Pending'; -- #CINV-5102 ($647.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 647.00, `balance_due` = 0.00, `customerID` = 189 WHERE `mgptracker_id` = 1687 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2744, `pharmacy_name` = 'BENNNETTS PHARMACY' WHERE `proc_trackerid` = 4960 AND `status` = 'SENT'; -- #CINV-9182 ($277.37)
UPDATE `mgp_maintracker` SET `amount_paid` = 277.37, `balance_due` = 0.00 WHERE `mgptracker_id` = 5649 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2848, `pharmacy_name` = 'BENNNETTS PHARMACY' WHERE `proc_trackerid` = 4859 AND `status` = 'SENT'; -- #CINV-9084 ($305.23)
UPDATE `mgp_maintracker` SET `amount_paid` = 305.23, `balance_due` = 0.00 WHERE `mgptracker_id` = 5546 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2919, `pharmacy_name` = 'BENNNETTS PHARMACY' WHERE `proc_trackerid` = 4784 AND `status` = 'SENT'; -- #CINV-9010 ($343.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 343.56, `balance_due` = 0.00 WHERE `mgptracker_id` = 5475 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 243, `erp_invoice_id` = 5197 WHERE `proc_trackerid` = 2643 AND `status` = 'SENT'; -- #CINV-6647 ($617.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 617.25, `balance_due` = 0.00, `customerID` = 243 WHERE `mgptracker_id` = 3194 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 477, `erp_invoice_id` = 3885 WHERE `proc_trackerid` = 3788 AND `status` = 'SENT'; -- #CINV-7999 ($353.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 353.86, `balance_due` = 0.00, `customerID` = 477 WHERE `mgptracker_id` = 4507 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 477, `erp_invoice_id` = 5163 WHERE `proc_trackerid` = 2598 AND `status` = 'SENT'; -- #CINV-6683 ($97.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 97.80, `balance_due` = 0.00, `customerID` = 477 WHERE `mgptracker_id` = 3228 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 477, `erp_invoice_id` = 5178 WHERE `proc_trackerid` = 2597 AND `status` = 'SENT'; -- #CINV-6668 ($314.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 314.90, `balance_due` = 0.00, `customerID` = 477 WHERE `mgptracker_id` = 3213 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 783, `erp_invoice_id` = 2957 WHERE `proc_trackerid` = 4827 AND `status` = 'SENT'; -- #CINV-8969 ($130.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.91, `balance_due` = 0.00, `customerID` = 783 WHERE `mgptracker_id` = 5437 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 783, `erp_invoice_id` = 3209 WHERE `proc_trackerid` = 4729 AND `status` = 'SENT'; -- #CINV-8715 ($435.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.73, `balance_due` = 0.00, `customerID` = 783 WHERE `mgptracker_id` = 5185 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 457, `erp_invoice_id` = 3030 WHERE `proc_trackerid` = 4704 AND `status` = 'SENT'; -- #CINV-8896 ($330.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 330.50, `balance_due` = 0.00, `customerID` = 457 WHERE `mgptracker_id` = 5364 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 457, `erp_invoice_id` = 4037 WHERE `proc_trackerid` = 3898 AND `status` = 'SENT'; -- #CINV-7845 ($169.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.20, `balance_due` = 0.00, `customerID` = 457 WHERE `mgptracker_id` = 4355 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 457, `erp_invoice_id` = 5167 WHERE `proc_trackerid` = 2599 AND `status` = 'SENT'; -- #CINV-6678 ($112.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.80, `balance_due` = 0.00, `customerID` = 457 WHERE `mgptracker_id` = 3224 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 457, `erp_invoice_id` = 6054 WHERE `proc_trackerid` = 1675 AND `status` = 'Pending'; -- #CINV-5766 ($112.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.80, `balance_due` = 0.00, `customerID` = 457 WHERE `mgptracker_id` = 2335 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3880 WHERE `proc_trackerid` = 3899 AND `status` = 'SENT'; -- #CINV-8005 ($182.19)
UPDATE `mgp_maintracker` SET `amount_paid` = 182.19, `balance_due` = 0.00 WHERE `mgptracker_id` = 4512 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5814 WHERE `proc_trackerid` = 1937 AND `status` = 'SENT'; -- #CINV-6014 ($131.48)
UPDATE `mgp_maintracker` SET `amount_paid` = 131.48, `balance_due` = 0.00 WHERE `mgptracker_id` = 2576 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 163, `erp_invoice_id` = 2854, `pharmacy_name` = 'BIOCARE PHARMACY' WHERE `proc_trackerid` = 5160 AND `status` = 'SENT'; -- #CINV-9073 ($169.78)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.78, `balance_due` = 0.00, `customerID` = 163 WHERE `mgptracker_id` = 5540 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 109, `erp_invoice_id` = 5812 WHERE `proc_trackerid` = 1938 AND `status` = 'SENT'; -- #CINV-6016 ($344.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 344.00, `balance_due` = 0.00, `customerID` = 109 WHERE `mgptracker_id` = 2578 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 109, `erp_invoice_id` = 6683 WHERE `proc_trackerid` = 991 AND `status` = 'Pending'; -- #CINV-5119 ($341.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 341.00, `balance_due` = 0.00, `customerID` = 109 WHERE `mgptracker_id` = 1704 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 613, `erp_invoice_id` = 2866 WHERE `proc_trackerid` = 5061 AND `status` = 'SENT'; -- #CINV-9063 ($364.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 364.73, `balance_due` = 0.00, `customerID` = 613 WHERE `mgptracker_id` = 5528 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 613, `erp_invoice_id` = 2944 WHERE `proc_trackerid` = 4792 AND `status` = 'SENT'; -- #CINV-8982 ($283.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 283.55, `balance_due` = 0.00, `customerID` = 613 WHERE `mgptracker_id` = 5450 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 613, `erp_invoice_id` = 3846 WHERE `proc_trackerid` = 4033 AND `status` = 'SENT'; -- #CINV-8040 ($162.77)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.77, `balance_due` = 0.00, `customerID` = 613 WHERE `mgptracker_id` = 4546 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 590, `erp_invoice_id` = 5113 WHERE `proc_trackerid` = 2505 AND `status` = 'SENT'; -- #CINV-6734 ($309.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 309.50, `balance_due` = 0.00, `customerID` = 590 WHERE `mgptracker_id` = 3278 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5502 WHERE `proc_trackerid` = 2527 AND `status` = 'SENT'; -- #CINV-6332 ($243.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 243.00, `balance_due` = 0.00, `customerID` = 74 WHERE `mgptracker_id` = 2888 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4559, `pharmacy_name` = 'BRADYS PHARMACY' WHERE `proc_trackerid` = 3352 AND `status` = 'SENT'; -- #CINV-7307 ($99.17)
UPDATE `mgp_maintracker` SET `amount_paid` = 99.17, `balance_due` = 0.00 WHERE `mgptracker_id` = 3832 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 798, `erp_invoice_id` = 2914 WHERE `proc_trackerid` = 5076 AND `status` = 'SENT'; -- #CINV-9015 ($330.11)
UPDATE `mgp_maintracker` SET `amount_paid` = 330.11, `balance_due` = 0.00, `customerID` = 798 WHERE `mgptracker_id` = 5480 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 564, `erp_invoice_id` = 5282 WHERE `proc_trackerid` = 2801 AND `status` = 'SENT'; -- #CINV-6559 ($101.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 101.30, `balance_due` = 0.00, `customerID` = 564 WHERE `mgptracker_id` = 3108 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 45, `erp_invoice_id` = 2806 WHERE `proc_trackerid` = 5102 AND `status` = 'SENT'; -- #CINV-9121 ($527.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 527.90, `balance_due` = 0.00, `customerID` = 45 WHERE `mgptracker_id` = 5587 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5251 WHERE `proc_trackerid` = 2528 AND `status` = 'SENT'; -- #CINV-6591 ($632.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 632.25, `balance_due` = 0.00, `customerID` = 45 WHERE `mgptracker_id` = 3139 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 45, `erp_invoice_id` = 6669 WHERE `proc_trackerid` = 992 AND `status` = 'Pending'; -- #CINV-5133 ($288.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 288.90, `balance_due` = 0.00, `customerID` = 45 WHERE `mgptracker_id` = 1718 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 287, `erp_invoice_id` = 6978, `pharmacy_name` = 'BROADWAY HEALTH PHARMACY' WHERE `proc_trackerid` = 746 AND `status` = 'Pending'; -- #CINV-4827 ($268.96)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.96, `balance_due` = 0.00, `customerID` = 287 WHERE `mgptracker_id` = 1411 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 505, `erp_invoice_id` = 2921 WHERE `proc_trackerid` = 5047 AND `status` = 'SENT'; -- #CINV-9008 ($158.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 158.46, `balance_due` = 0.00, `customerID` = 505 WHERE `mgptracker_id` = 5473 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 505, `erp_invoice_id` = 3243 WHERE `proc_trackerid` = 4730 AND `status` = 'SENT'; -- #CINV-8679 ($118.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.85, `balance_due` = 0.00, `customerID` = 505 WHERE `mgptracker_id` = 5151 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 505, `erp_invoice_id` = 5494 WHERE `proc_trackerid` = 2482 AND `status` = 'SENT'; -- #CINV-6339 ($323.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 323.00, `balance_due` = 0.00, `customerID` = 505 WHERE `mgptracker_id` = 2896 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 386, `erp_invoice_id` = 6621 WHERE `proc_trackerid` = 982 AND `status` = 'Pending'; -- #CINV-5182 ($144.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 144.83, `balance_due` = 0.00, `customerID` = 386 WHERE `mgptracker_id` = 1766 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 873, `erp_invoice_id` = 5159, `pharmacy_name` = 'BUCKLEY\'S DRUG STORE' WHERE `proc_trackerid` = 2449 AND `status` = 'SENT'; -- #CINV-6687 ($411.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 411.83, `balance_due` = 0.00, `customerID` = 873 WHERE `mgptracker_id` = 3232 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3887 WHERE `proc_trackerid` = 3900 AND `status` = 'SENT'; -- #CINV-7997 ($336.78)
UPDATE `mgp_maintracker` SET `amount_paid` = 336.78, `balance_due` = 0.00 WHERE `mgptracker_id` = 4505 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 429, `erp_invoice_id` = 3923 WHERE `proc_trackerid` = 3901 AND `status` = 'SENT'; -- #CINV-7959 ($168.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 168.20, `balance_due` = 0.00, `customerID` = 429 WHERE `mgptracker_id` = 4469 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 429, `erp_invoice_id` = 5164 WHERE `proc_trackerid` = 2600 AND `status` = 'SENT'; -- #CINV-6682 ($209.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 209.55, `balance_due` = 0.00, `customerID` = 429 WHERE `mgptracker_id` = 3227 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 429, `erp_invoice_id` = 6331 WHERE `proc_trackerid` = 1318 AND `status` = 'Pending'; -- #CINV-5478 ($139.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 139.60, `balance_due` = 0.00, `customerID` = 429 WHERE `mgptracker_id` = 2058 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 324, `erp_invoice_id` = 3099 WHERE `proc_trackerid` = 4793 AND `status` = 'SENT'; -- #CINV-8826 ($159.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 159.10, `balance_due` = 0.00, `customerID` = 324 WHERE `mgptracker_id` = 5295 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 536, `erp_invoice_id` = 2876 WHERE `proc_trackerid` = 4815 AND `status` = 'SENT'; -- #CINV-9051 ($451.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 451.76, `balance_due` = 0.00, `customerID` = 536 WHERE `mgptracker_id` = 5518 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 536, `erp_invoice_id` = 4364, `pharmacy_name` = 'CARE RX PHARMACY LLC' WHERE `proc_trackerid` = 3250 AND `status` = 'SENT'; -- #CINV-7509 ($441.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 441.60, `balance_due` = 0.00, `customerID` = 536 WHERE `mgptracker_id` = 4027 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 536, `erp_invoice_id` = 4980 WHERE `proc_trackerid` = 2638 AND `status` = 'SENT'; -- #CINV-6871 ($841.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 841.20, `balance_due` = 0.00, `customerID` = 536 WHERE `mgptracker_id` = 3411 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 172, `erp_invoice_id` = 3040 WHERE `proc_trackerid` = 4868 AND `status` = 'SENT'; -- #CINV-8888 ($177.23)
UPDATE `mgp_maintracker` SET `amount_paid` = 177.23, `balance_due` = 0.00, `customerID` = 172 WHERE `mgptracker_id` = 5354 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 172, `erp_invoice_id` = 3832 WHERE `proc_trackerid` = 4034 AND `status` = 'SENT'; -- #CINV-8055 ($188.11)
UPDATE `mgp_maintracker` SET `amount_paid` = 188.11, `balance_due` = 0.00, `customerID` = 172 WHERE `mgptracker_id` = 4560 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 172, `erp_invoice_id` = 4281 WHERE `proc_trackerid` = 3720 AND `status` = 'SENT'; -- #CINV-7594 ($125.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.40, `balance_due` = 0.00, `customerID` = 172 WHERE `mgptracker_id` = 4110 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5283 WHERE `proc_trackerid` = 2529 AND `status` = 'SENT'; -- #CINV-6558 ($128.09)
UPDATE `mgp_maintracker` SET `amount_paid` = 128.09, `balance_due` = 0.00, `customerID` = 172 WHERE `mgptracker_id` = 3107 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 172, `erp_invoice_id` = 5966 WHERE `proc_trackerid` = 1676 AND `status` = 'Pending'; -- #CINV-5859 ($118.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.44, `balance_due` = 0.00, `customerID` = 172 WHERE `mgptracker_id` = 2424 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 126, `erp_invoice_id` = 4465 WHERE `proc_trackerid` = 3353 AND `status` = 'SENT'; -- #CINV-7403 ($356.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 356.60, `balance_due` = 0.00, `customerID` = 126 WHERE `mgptracker_id` = 3926 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 610, `erp_invoice_id` = 4819 WHERE `proc_trackerid` = 2925 AND `status` = 'SENT'; -- #CINV-7042 ($402.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 402.25, `balance_due` = 0.00, `customerID` = 610 WHERE `mgptracker_id` = 3572 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 876, `erp_invoice_id` = 4271, `pharmacy_name` = 'CARLS PHARMACY' WHERE `proc_trackerid` = 3483 AND `status` = 'SENT'; -- #CINV-7604 ($413.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 413.30, `balance_due` = 0.00, `customerID` = 876 WHERE `mgptracker_id` = 4120 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 876, `erp_invoice_id` = 4446, `pharmacy_name` = 'CARLS PHARMACY' WHERE `proc_trackerid` = 3482 AND `status` = 'SENT'; -- #CINV-7423 ($278.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 278.30, `balance_due` = 0.00, `customerID` = 876 WHERE `mgptracker_id` = 3945 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 876, `erp_invoice_id` = 4669, `pharmacy_name` = 'CARLS PHARMACY' WHERE `proc_trackerid` = 3170 AND `status` = 'SENT'; -- #CINV-7196 ($330.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 330.64, `balance_due` = 0.00, `customerID` = 876 WHERE `mgptracker_id` = 3722 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 876, `erp_invoice_id` = 4723, `pharmacy_name` = 'CARLS PHARMACY' WHERE `proc_trackerid` = 3169 AND `status` = 'SENT'; -- #CINV-7138 ($162.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.76, `balance_due` = 0.00, `customerID` = 876 WHERE `mgptracker_id` = 3668 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 542, `erp_invoice_id` = 3871 WHERE `proc_trackerid` = 3970 AND `status` = 'SENT'; -- #CINV-8014 ($149.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.75, `balance_due` = 0.00, `customerID` = 542 WHERE `mgptracker_id` = 4521 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 340, `erp_invoice_id` = 2909, `pharmacy_name` = 'CATHERINE STREET PHARMACY' WHERE `proc_trackerid` = 5152 AND `status` = 'SENT'; -- #CINV-9019 ($205.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.85, `balance_due` = 0.00, `customerID` = 340 WHERE `mgptracker_id` = 5485 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 340, `erp_invoice_id` = 5560 WHERE `proc_trackerid` = 2208 AND `status` = 'SENT'; -- #CINV-6271 ($148.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 148.18, `balance_due` = 0.00, `customerID` = 340 WHERE `mgptracker_id` = 2830 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 205, `erp_invoice_id` = 6813 WHERE `proc_trackerid` = 1336 AND `status` = 'Pending'; -- #CINV-4990 ($195.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.30, `balance_due` = 0.00, `customerID` = 205 WHERE `mgptracker_id` = 1576 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2981 WHERE `proc_trackerid` = 4731 AND `status` = 'SENT'; -- #CINV-8946 ($422.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 422.42, `balance_due` = 0.00, `customerID` = 432 WHERE `mgptracker_id` = 5413 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 644, `erp_invoice_id` = 3904 WHERE `proc_trackerid` = 3866 AND `status` = 'SENT'; -- #CINV-7978 ($646.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 646.25, `balance_due` = 0.00, `customerID` = 644 WHERE `mgptracker_id` = 4488 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 238, `erp_invoice_id` = 2656 WHERE `proc_trackerid` = 5084 AND `status` = 'SENT'; -- #CINV-9276 ($256.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 256.16, `balance_due` = 0.00, `customerID` = 238 WHERE `mgptracker_id` = 5737 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 238, `erp_invoice_id` = 2734, `pharmacy_name` = 'CENTRAL AVENUE PHARMACY' WHERE `proc_trackerid` = 4961 AND `status` = 'SENT'; -- #CINV-9194 ($254.13)
UPDATE `mgp_maintracker` SET `amount_paid` = 254.13, `balance_due` = 0.00, `customerID` = 238 WHERE `mgptracker_id` = 5659 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 238, `erp_invoice_id` = 2859, `pharmacy_name` = 'CENTRAL AVENUE PHARMACY' WHERE `proc_trackerid` = 4816 AND `status` = 'SENT'; -- #CINV-9068 ($207.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 207.69, `balance_due` = 0.00, `customerID` = 238 WHERE `mgptracker_id` = 5535 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 238, `erp_invoice_id` = 5872 WHERE `proc_trackerid` = 1715 AND `status` = 'Pending'; -- #CINV-5956 ($209.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 209.94, `balance_due` = 0.00, `customerID` = 238 WHERE `mgptracker_id` = 2518 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 238, `erp_invoice_id` = 5953 WHERE `proc_trackerid` = 1677 AND `status` = 'Pending'; -- #CINV-5872 ($172.29)
UPDATE `mgp_maintracker` SET `amount_paid` = 172.29, `balance_due` = 0.00, `customerID` = 238 WHERE `mgptracker_id` = 2437 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 814, `erp_invoice_id` = 2899 WHERE `proc_trackerid` = 4828 AND `status` = 'SENT'; -- #CINV-9030 ($151.93)
UPDATE `mgp_maintracker` SET `amount_paid` = 151.93, `balance_due` = 0.00, `customerID` = 814 WHERE `mgptracker_id` = 5496 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2551, `pharmacy_name` = 'CENTRAL JERSEY PHARMACY' WHERE `proc_trackerid` = 5157 AND `status` = 'SENT'; -- #CINV-9378 ($405.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 405.38, `balance_due` = 0.00 WHERE `mgptracker_id` = 5837 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5363, `pharmacy_name` = 'CENTRAL JERSEY PHARMACY' WHERE `proc_trackerid` = 2209 AND `status` = 'SENT'; -- #CINV-6478 ($430.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 430.55, `balance_due` = 0.00 WHERE `mgptracker_id` = 3027 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5918 WHERE `proc_trackerid` = 1678 AND `status` = 'Pending'; -- #CINV-5906 ($144.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 144.00, `balance_due` = 0.00 WHERE `mgptracker_id` = 2472 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6006 WHERE `proc_trackerid` = 1578 AND `status` = 'Pending'; -- #CINV-5816 ($276.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 276.49, `balance_due` = 0.00 WHERE `mgptracker_id` = 2383 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6545 WHERE `proc_trackerid` = 986 AND `status` = 'Pending'; -- #CINV-5259 ($188.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 188.74, `balance_due` = 0.00 WHERE `mgptracker_id` = 1844 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 786, `erp_invoice_id` = 3153 WHERE `proc_trackerid` = 4756 AND `status` = 'SENT'; -- #CINV-8771 ($261.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 261.27, `balance_due` = 0.00, `customerID` = 786 WHERE `mgptracker_id` = 5241 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 428, `erp_invoice_id` = 5539 WHERE `proc_trackerid` = 2248 AND `status` = 'SENT'; -- #CINV-6293 ($159.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 159.94, `balance_due` = 0.00, `customerID` = 428 WHERE `mgptracker_id` = 2851 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 546, `erp_invoice_id` = 4265, `pharmacy_name` = 'CHARLOTTE FAMILY PHARMACY' WHERE `proc_trackerid` = 3504 AND `status` = 'SENT'; -- #CINV-7610 ($431.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 431.40, `balance_due` = 0.00, `customerID` = 546 WHERE `mgptracker_id` = 4126 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 546, `erp_invoice_id` = 4475 WHERE `proc_trackerid` = 3354 AND `status` = 'SENT'; -- #CINV-7391 ($539.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 539.25, `balance_due` = 0.00, `customerID` = 546 WHERE `mgptracker_id` = 3916 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3858, `pharmacy_name` = 'CHERRYS PHARMACY' WHERE `proc_trackerid` = 4046 AND `status` = 'SENT'; -- #CINV-8028 ($380.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 380.95, `balance_due` = 0.00 WHERE `mgptracker_id` = 4534 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 333, `erp_invoice_id` = 3861 WHERE `proc_trackerid` = 3714 AND `status` = 'SENT'; -- #CINV-8025 ($298.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 298.01, `balance_due` = 0.00, `customerID` = 333 WHERE `mgptracker_id` = 4531 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 333, `erp_invoice_id` = 5254 WHERE `proc_trackerid` = 2313 AND `status` = 'SENT'; -- #CINV-6588 ($291.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.49, `balance_due` = 0.00, `customerID` = 333 WHERE `mgptracker_id` = 3136 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 333, `erp_invoice_id` = 6551 WHERE `proc_trackerid` = 975 AND `status` = 'Pending'; -- #CINV-5253 ($291.33)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.33, `balance_due` = 0.00, `customerID` = 333 WHERE `mgptracker_id` = 1838 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 534, `erp_invoice_id` = 2618 WHERE `proc_trackerid` = 5085 AND `status` = 'SENT'; -- #CINV-9312 ($354.72)
UPDATE `mgp_maintracker` SET `amount_paid` = 354.72, `balance_due` = 0.00, `customerID` = 534 WHERE `mgptracker_id` = 5773 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 534, `erp_invoice_id` = 5532 WHERE `proc_trackerid` = 2210 AND `status` = 'SENT'; -- #CINV-6301 ($198.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 198.20, `balance_due` = 0.00, `customerID` = 534 WHERE `mgptracker_id` = 2858 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2767 WHERE `proc_trackerid` = 4917 AND `status` = 'SENT'; -- #CINV-9176 ($255.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 255.73, `balance_due` = 0.00 WHERE `mgptracker_id` = 5626 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2833, `pharmacy_name` = 'CHRIS EXPRESS DRUGS' WHERE `proc_trackerid` = 4860 AND `status` = 'SENT'; -- #CINV-9095 ($354.51)
UPDATE `mgp_maintracker` SET `amount_paid` = 354.51, `balance_due` = 0.00 WHERE `mgptracker_id` = 5560 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2892 WHERE `proc_trackerid` = 4817 AND `status` = 'SENT'; -- #CINV-9038 ($255.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 255.94, `balance_due` = 0.00 WHERE `mgptracker_id` = 5503 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3697 WHERE `proc_trackerid` = 3978 AND `status` = 'SENT'; -- #CINV-8205 ($471.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 471.47, `balance_due` = 0.00 WHERE `mgptracker_id` = 4696 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3770 WHERE `proc_trackerid` = 3822 AND `status` = 'SENT'; -- #CINV-8120 ($460.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 460.90, `balance_due` = 0.00 WHERE `mgptracker_id` = 4623 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3821 WHERE `proc_trackerid` = 3775 AND `status` = 'SENT'; -- #CINV-8065 ($297.61)
UPDATE `mgp_maintracker` SET `amount_paid` = 297.61, `balance_due` = 0.00 WHERE `mgptracker_id` = 4571 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3856 WHERE `proc_trackerid` = 3715 AND `status` = 'SENT'; -- #CINV-8030 ($466.89)
UPDATE `mgp_maintracker` SET `amount_paid` = 466.89, `balance_due` = 0.00 WHERE `mgptracker_id` = 4536 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4129 WHERE `proc_trackerid` = 3498 AND `status` = 'SENT'; -- #CINV-7750 ($437.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 437.01, `balance_due` = 0.00 WHERE `mgptracker_id` = 4263 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4329 WHERE `proc_trackerid` = 3283 AND `status` = 'SENT'; -- #CINV-7545 ($313.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 313.12, `balance_due` = 0.00 WHERE `mgptracker_id` = 4062 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4394, `pharmacy_name` = 'CHRIS EXPRESS DRUGS' WHERE `proc_trackerid` = 3212 AND `status` = 'SENT'; -- #CINV-7477 ($281.77)
UPDATE `mgp_maintracker` SET `amount_paid` = 281.77, `balance_due` = 0.00 WHERE `mgptracker_id` = 3997 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4488 WHERE `proc_trackerid` = 3140 AND `status` = 'SENT'; -- #CINV-7378 ($428.39)
UPDATE `mgp_maintracker` SET `amount_paid` = 428.39, `balance_due` = 0.00 WHERE `mgptracker_id` = 3903 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4605 WHERE `proc_trackerid` = 3048 AND `status` = 'SENT'; -- #CINV-7260 ($279.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 279.65, `balance_due` = 0.00 WHERE `mgptracker_id` = 3786 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4649 WHERE `proc_trackerid` = 2974 AND `status` = 'SENT'; -- #CINV-7216 ($113.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 113.74, `balance_due` = 0.00 WHERE `mgptracker_id` = 3742 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4654 WHERE `proc_trackerid` = 2973 AND `status` = 'SENT'; -- #CINV-7211 ($276.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 276.58, `balance_due` = 0.00 WHERE `mgptracker_id` = 3737 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4725 WHERE `proc_trackerid` = 2882 AND `status` = 'SENT'; -- #CINV-7136 ($288.92)
UPDATE `mgp_maintracker` SET `amount_paid` = 288.92, `balance_due` = 0.00 WHERE `mgptracker_id` = 3666 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4862 WHERE `proc_trackerid` = 2756 AND `status` = 'SENT'; -- #CINV-6993 ($284.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 284.05, `balance_due` = 0.00 WHERE `mgptracker_id` = 3529 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4943 WHERE `proc_trackerid` = 2660 AND `status` = 'SENT'; -- #CINV-6907 ($652.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 652.30, `balance_due` = 0.00 WHERE `mgptracker_id` = 3448 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5089 WHERE `proc_trackerid` = 2530 AND `status` = 'SENT'; -- #CINV-6760 ($327.98)
UPDATE `mgp_maintracker` SET `amount_paid` = 327.98, `balance_due` = 0.00 WHERE `mgptracker_id` = 3302 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5201 WHERE `proc_trackerid` = 2383 AND `status` = 'SENT'; -- #CINV-6643 ($336.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 336.16, `balance_due` = 0.00 WHERE `mgptracker_id` = 3190 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5214 WHERE `proc_trackerid` = 2382 AND `status` = 'SENT'; -- #CINV-6630 ($277.06)
UPDATE `mgp_maintracker` SET `amount_paid` = 277.06, `balance_due` = 0.00 WHERE `mgptracker_id` = 3177 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5317 WHERE `proc_trackerid` = 2271 AND `status` = 'Pending'; -- #CINV-6524 ($490.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 490.73, `balance_due` = 0.00 WHERE `mgptracker_id` = 3073 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5401, `pharmacy_name` = 'CHRIS EXPRESS DRUGS' WHERE `proc_trackerid` = 2185 AND `status` = 'SENT'; -- #CINV-6438 ($427.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 427.66, `balance_due` = 0.00 WHERE `mgptracker_id` = 2989 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6254 WHERE `proc_trackerid` = 1343 AND `status` = 'WEBSITE'; -- #CINV-5560 ($321.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 321.91, `balance_due` = 0.00 WHERE `mgptracker_id` = 2135 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6387 WHERE `proc_trackerid` = 1175 AND `status` = 'WEBSITE'; -- #CINV-5417 ($634.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 634.76, `balance_due` = 0.00 WHERE `mgptracker_id` = 2002 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6530 WHERE `proc_trackerid` = 1026 AND `status` = 'Website'; -- #CINV-5274 ($661.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 661.87, `balance_due` = 0.00 WHERE `mgptracker_id` = 1859 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6641 WHERE `proc_trackerid` = 923 AND `status` = 'Pending'; -- #CINV-5161 ($557.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 557.58, `balance_due` = 0.00 WHERE `mgptracker_id` = 1746 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6716 WHERE `proc_trackerid` = 817 AND `status` = 'Pending'; -- #CINV-5087 ($455.41)
UPDATE `mgp_maintracker` SET `amount_paid` = 455.41, `balance_due` = 0.00 WHERE `mgptracker_id` = 1671 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6951, `pharmacy_name` = 'CHRIS EXPRESS DRUGS' WHERE `proc_trackerid` = 591 AND `status` = 'Pending'; -- #CINV-4853 ($503.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 503.46, `balance_due` = 0.00 WHERE `mgptracker_id` = 1438 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 817, `erp_invoice_id` = 2753, `pharmacy_name` = 'CHRIS EXPRESS DRUGS 2' WHERE `proc_trackerid` = 4944 AND `status` = 'SENT'; -- #CINV-9164 ($126.81)
UPDATE `mgp_maintracker` SET `amount_paid` = 126.81, `balance_due` = 0.00, `customerID` = 817 WHERE `mgptracker_id` = 5640 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 817, `erp_invoice_id` = 2943 WHERE `proc_trackerid` = 4785 AND `status` = 'SENT'; -- #CINV-8981 ($174.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 174.36, `balance_due` = 0.00, `customerID` = 817 WHERE `mgptracker_id` = 5451 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6746 WHERE `proc_trackerid` = 818 AND `status` = 'Pending'; -- #CINV-5056 ($511.34)
UPDATE `mgp_maintracker` SET `amount_paid` = 511.34, `balance_due` = 0.00 WHERE `mgptracker_id` = 1641 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6852 WHERE `proc_trackerid` = 729 AND `status` = 'Pending'; -- #CINV-4952 ($420.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 420.56, `balance_due` = 0.00 WHERE `mgptracker_id` = 1537 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 856, `erp_invoice_id` = 2586 WHERE `proc_trackerid` = 5140 AND `status` = 'SENT'; -- #CINV-9343 ($533.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 533.91, `balance_due` = 0.00, `customerID` = 856 WHERE `mgptracker_id` = 5803 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 30, `erp_invoice_id` = 4045 WHERE `proc_trackerid` = 3971 AND `status` = 'SENT'; -- #CINV-7837 ($364.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 364.20, `balance_due` = 0.00, `customerID` = 30 WHERE `mgptracker_id` = 4347 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 482, `erp_invoice_id` = 3930 WHERE `proc_trackerid` = 3942 AND `status` = 'SENT'; -- #CINV-7952 ($493.52)
UPDATE `mgp_maintracker` SET `amount_paid` = 493.52, `balance_due` = 0.00, `customerID` = 482 WHERE `mgptracker_id` = 4462 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 482, `erp_invoice_id` = 5901 WHERE `proc_trackerid` = 1679 AND `status` = 'Pending'; -- #CINV-5924 ($148.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 148.55, `balance_due` = 0.00, `customerID` = 482 WHERE `mgptracker_id` = 2489 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 134, `erp_invoice_id` = 2824 WHERE `proc_trackerid` = 5153 AND `status` = 'SENT'; -- #CINV-9106 ($596.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 596.32, `balance_due` = 0.00, `customerID` = 134 WHERE `mgptracker_id` = 5569 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3943, `pharmacy_name` = 'COLONIAL HEIGHTS PHARMACY INC.' WHERE `proc_trackerid` = 3867 AND `status` = 'SENT'; -- #CINV-7939 ($773.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 773.65, `balance_due` = 0.00 WHERE `mgptracker_id` = 4449 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6031, `pharmacy_name` = 'COLONIAL HIEGHTS PHARMACY' WHERE `proc_trackerid` = 1716 AND `status` = 'Pending'; -- #CINV-5788 ($678.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 678.45, `balance_due` = 0.00 WHERE `mgptracker_id` = 2358 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 237, `erp_invoice_id` = 3886 WHERE `proc_trackerid` = 3902 AND `status` = 'SENT'; -- #CINV-7998 ($899.11)
UPDATE `mgp_maintracker` SET `amount_paid` = 899.11, `balance_due` = 0.00, `customerID` = 237 WHERE `mgptracker_id` = 4506 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 237, `erp_invoice_id` = 6549 WHERE `proc_trackerid` = 993 AND `status` = 'Pending'; -- #CINV-5256 ($162.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.90, `balance_due` = 0.00, `customerID` = 237 WHERE `mgptracker_id` = 1840 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 718, `erp_invoice_id` = 2546, `pharmacy_name` = 'COOK & FORTENBERRY PHARMACY' WHERE `proc_trackerid` = 5155 AND `status` = 'SENT'; -- #CINV-9383 ($261.68)
UPDATE `mgp_maintracker` SET `amount_paid` = 261.68, `balance_due` = 0.00, `customerID` = 718 WHERE `mgptracker_id` = 5842 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 718, `erp_invoice_id` = 2732, `pharmacy_name` = 'COOK & FORTENBERRY PHARMACY' WHERE `proc_trackerid` = 5154 AND `status` = 'SENT'; -- #CINV-9210 ($173.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 173.62, `balance_due` = 0.00, `customerID` = 718 WHERE `mgptracker_id` = 5661 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6953, `pharmacy_name` = 'CORT DRUGS PHARMACY' WHERE `proc_trackerid` = 660 AND `status` = 'Pending'; -- #CINV-4851 ($181.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 181.83, `balance_due` = 0.00 WHERE `mgptracker_id` = 1436 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 514, `erp_invoice_id` = 2773 WHERE `proc_trackerid` = 5063 AND `status` = 'SENT'; -- #CINV-9153 ($408.31)
UPDATE `mgp_maintracker` SET `amount_paid` = 408.31, `balance_due` = 0.00, `customerID` = 514 WHERE `mgptracker_id` = 5620 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2991, `pharmacy_name` = 'COWBOY DRUGS' WHERE `proc_trackerid` = 4706 AND `status` = 'SENT'; -- #CINV-8936 ($420.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 420.18, `balance_due` = 0.00 WHERE `mgptracker_id` = 5403 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3142, `pharmacy_name` = 'COWBOY DRUGS' WHERE `proc_trackerid` = 4705 AND `status` = 'SENT'; -- #CINV-8780 ($180.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 180.10, `balance_due` = 0.00 WHERE `mgptracker_id` = 5251 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 435, `erp_invoice_id` = 2751 WHERE `proc_trackerid` = 5141 AND `status` = 'SENT'; -- #CINV-9179 ($181.79)
UPDATE `mgp_maintracker` SET `amount_paid` = 181.79, `balance_due` = 0.00, `customerID` = 435 WHERE `mgptracker_id` = 5642 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 435, `erp_invoice_id` = 5278 WHERE `proc_trackerid` = 2507 AND `status` = 'SENT'; -- #CINV-6563 ($157.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 157.18, `balance_due` = 0.00, `customerID` = 435 WHERE `mgptracker_id` = 3112 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 762, `erp_invoice_id` = 2982 WHERE `proc_trackerid` = 4763 AND `status` = 'SENT'; -- #CINV-8945 ($115.34)
UPDATE `mgp_maintracker` SET `amount_paid` = 115.34, `balance_due` = 0.00, `customerID` = 762 WHERE `mgptracker_id` = 5412 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 762, `erp_invoice_id` = 3110 WHERE `proc_trackerid` = 4762 AND `status` = 'SENT'; -- #CINV-8815 ($251.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 251.49, `balance_due` = 0.00, `customerID` = 762 WHERE `mgptracker_id` = 5284 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 762, `erp_invoice_id` = 3233 WHERE `proc_trackerid` = 4732 AND `status` = 'SENT'; -- #CINV-8688 ($131.13)
UPDATE `mgp_maintracker` SET `amount_paid` = 131.13, `balance_due` = 0.00, `customerID` = 762 WHERE `mgptracker_id` = 5161 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 351, `erp_invoice_id` = 4456 WHERE `proc_trackerid` = 3356 AND `status` = 'SENT'; -- #CINV-7413 ($136.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 136.60, `balance_due` = 0.00, `customerID` = 351 WHERE `mgptracker_id` = 3935 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 351, `erp_invoice_id` = 6019 WHERE `proc_trackerid` = 1680 AND `status` = 'Pending'; -- #CINV-5803 ($171.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 171.85, `balance_due` = 0.00, `customerID` = 351 WHERE `mgptracker_id` = 2370 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 351, `erp_invoice_id` = 6655 WHERE `proc_trackerid` = 994 AND `status` = 'Pending'; -- #CINV-5145 ($136.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 136.60, `balance_due` = 0.00, `customerID` = 351 WHERE `mgptracker_id` = 1732 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 351, `erp_invoice_id` = 6909, `pharmacy_name` = 'CROWN PHARMACY' WHERE `proc_trackerid` = 756 AND `status` = 'Pending'; -- #CINV-4895 ($136.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 136.60, `balance_due` = 0.00, `customerID` = 351 WHERE `mgptracker_id` = 1480 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 356, `erp_invoice_id` = 5274 WHERE `proc_trackerid` = 2519 AND `status` = 'SENT'; -- #CINV-6567 ($289.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 289.35, `balance_due` = 0.00, `customerID` = 356 WHERE `mgptracker_id` = 3116 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6366 WHERE `proc_trackerid` = 1217 AND `status` = 'WEBSITE'; -- #CINV-5443 ($396.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 396.66, `balance_due` = 0.00, `customerID` = 356 WHERE `mgptracker_id` = 2023 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 356, `erp_invoice_id` = 6865 WHERE `proc_trackerid` = 1028 AND `status` = 'Pending'; -- #CINV-4938 ($335.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 335.30, `balance_due` = 0.00, `customerID` = 356 WHERE `mgptracker_id` = 1524 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 391, `erp_invoice_id` = 2888 WHERE `proc_trackerid` = 5089 AND `status` = 'SENT'; -- #CINV-9061 ($412.39)
UPDATE `mgp_maintracker` SET `amount_paid` = 412.39, `balance_due` = 0.00, `customerID` = 391 WHERE `mgptracker_id` = 5507 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 391, `erp_invoice_id` = 4033 WHERE `proc_trackerid` = 3972 AND `status` = 'SENT'; -- #CINV-7849 ($221.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 221.70, `balance_due` = 0.00, `customerID` = 391 WHERE `mgptracker_id` = 4359 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 391, `erp_invoice_id` = 6588 WHERE `proc_trackerid` = 1041 AND `status` = 'Pending'; -- #CINV-5216 ($186.28)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.28, `balance_due` = 0.00, `customerID` = 391 WHERE `mgptracker_id` = 1801 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 2621 WHERE `proc_trackerid` = 5161 AND `status` = 'SENT'; -- #CINV-9309 ($531.13)
UPDATE `mgp_maintracker` SET `amount_paid` = 531.13, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 5770 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 2790 WHERE `proc_trackerid` = 5077 AND `status` = 'SENT'; -- #CINV-9136 ($376.24)
UPDATE `mgp_maintracker` SET `amount_paid` = 376.24, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 5603 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 2929 WHERE `proc_trackerid` = 4958 AND `status` = 'SENT'; -- #CINV-9000 ($384.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 384.55, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 5465 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 6062 WHERE `proc_trackerid` = 1622 AND `status` = 'Pending'; -- #CINV-5757 ($120.96)
UPDATE `mgp_maintracker` SET `amount_paid` = 120.96, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 2327 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 6240 WHERE `proc_trackerid` = 1405 AND `status` = 'Pending'; -- #CINV-5574 ($264.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 264.44, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 2149 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 117, `erp_invoice_id` = 6996 WHERE `proc_trackerid` = 655 AND `status` = 'Pending'; -- #CINV4808 ($268.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.16, `balance_due` = 0.00, `customerID` = 117 WHERE `mgptracker_id` = 1393 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 24, `erp_invoice_id` = 4327 WHERE `proc_trackerid` = 3616 AND `status` = 'SENT'; -- #CINV-7547 ($129.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.80, `balance_due` = 0.00, `customerID` = 24 WHERE `mgptracker_id` = 4064 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 24, `erp_invoice_id` = 4335 WHERE `proc_trackerid` = 3615 AND `status` = 'SENT'; -- #CINV-7539 ($227.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 227.60, `balance_due` = 0.00, `customerID` = 24 WHERE `mgptracker_id` = 4056 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 24, `erp_invoice_id` = 5362 WHERE `proc_trackerid` = 2275 AND `status` = 'SENT'; -- #CINV-6479 ($267.22)
UPDATE `mgp_maintracker` SET `amount_paid` = 267.22, `balance_due` = 0.00, `customerID` = 24 WHERE `mgptracker_id` = 3028 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 680, `erp_invoice_id` = 2653 WHERE `proc_trackerid` = 5117 AND `status` = 'SENT'; -- #CINV-9279 ($362.79)
UPDATE `mgp_maintracker` SET `amount_paid` = 362.79, `balance_due` = 0.00, `customerID` = 680 WHERE `mgptracker_id` = 5740 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 680, `erp_invoice_id` = 3748 WHERE `proc_trackerid` = 4094 AND `status` = 'SENT'; -- #CINV-8143 ($229.11)
UPDATE `mgp_maintracker` SET `amount_paid` = 229.11, `balance_due` = 0.00, `customerID` = 680 WHERE `mgptracker_id` = 4645 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 680, `erp_invoice_id` = 3796 WHERE `proc_trackerid` = 3868 AND `status` = 'SENT'; -- #CINV-8092 ($191.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 191.47, `balance_due` = 0.00, `customerID` = 680 WHERE `mgptracker_id` = 4596 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 680, `erp_invoice_id` = 4320 WHERE `proc_trackerid` = 3357 AND `status` = 'SENT'; -- #CINV-7554 ($167.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 167.10, `balance_due` = 0.00, `customerID` = 680 WHERE `mgptracker_id` = 4071 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6036 WHERE `proc_trackerid` = 1717 AND `status` = 'Pending'; -- #CINV-5783 ($136.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 136.00, `balance_due` = 0.00 WHERE `mgptracker_id` = 2353 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4878 WHERE `proc_trackerid` = 3175 AND `status` = 'Pending'; -- #CINV-6977 ($1147.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 1147.30, `balance_due` = 0.00 WHERE `mgptracker_id` = 3513 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5190 WHERE `proc_trackerid` = 2639 AND `status` = 'SENT'; -- #CINV-6654 ($723.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 723.70, `balance_due` = 0.00 WHERE `mgptracker_id` = 3201 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5923 WHERE `proc_trackerid` = 2235 AND `status` = 'Pending'; -- #CINV-5900 ($823.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 823.25, `balance_due` = 0.00 WHERE `mgptracker_id` = 2467 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6769 WHERE `proc_trackerid` = 1030 AND `status` = 'Pending'; -- #CINV-5035 ($520.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 520.70, `balance_due` = 0.00 WHERE `mgptracker_id` = 1620 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5276 WHERE `proc_trackerid` = 2531 AND `status` = 'SENT'; -- #CINV-6565 ($420.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 420.35, `balance_due` = 0.00, `customerID` = 143 WHERE `mgptracker_id` = 3114 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 143, `erp_invoice_id` = 6672 WHERE `proc_trackerid` = 995 AND `status` = 'Pending'; -- #CINV-5131 ($291.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.75, `balance_due` = 0.00, `customerID` = 143 WHERE `mgptracker_id` = 1715 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 605, `erp_invoice_id` = 4674 WHERE `proc_trackerid` = 3507 AND `status` = 'SENT'; -- #CINV-7191 ($738.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 738.70, `balance_due` = 0.00, `customerID` = 605 WHERE `mgptracker_id` = 3717 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 453, `erp_invoice_id` = 4550 WHERE `proc_trackerid` = 3366 AND `status` = 'SENT'; -- #CINV-7316 ($234.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 234.20, `balance_due` = 0.00, `customerID` = 453 WHERE `mgptracker_id` = 3841 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 453, `erp_invoice_id` = 5023 WHERE `proc_trackerid` = 3003 AND `status` = 'Pending'; -- #CINV-6827 ($812.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 812.75, `balance_due` = 0.00, `customerID` = 453 WHERE `mgptracker_id` = 3368 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 453, `erp_invoice_id` = 5594 WHERE `proc_trackerid` = 2236 AND `status` = 'Pending'; -- #CINV-6239 ($647.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 647.50, `balance_due` = 0.00, `customerID` = 453 WHERE `mgptracker_id` = 2796 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 254, `erp_invoice_id` = 3926 WHERE `proc_trackerid` = 3869 AND `status` = 'SENT'; -- #CINV-7956 ($430.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 430.30, `balance_due` = 0.00, `customerID` = 254 WHERE `mgptracker_id` = 4466 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 254, `erp_invoice_id` = 4986 WHERE `proc_trackerid` = 2644 AND `status` = 'SENT'; -- #CINV-6864 ($404.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 404.45, `balance_due` = 0.00, `customerID` = 254 WHERE `mgptracker_id` = 3405 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 425, `erp_invoice_id` = 6367 WHERE `proc_trackerid` = 1255 AND `status` = 'Pending'; -- #CINV-5442 ($184.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 184.80, `balance_due` = 0.00, `customerID` = 425 WHERE `mgptracker_id` = 2022 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 538, `erp_invoice_id` = 4637 WHERE `proc_trackerid` = 3063 AND `status` = 'SENT'; -- #CINV-7228 ($174.08)
UPDATE `mgp_maintracker` SET `amount_paid` = 174.08, `balance_due` = 0.00, `customerID` = 538 WHERE `mgptracker_id` = 3754 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 745, `erp_invoice_id` = 3711 WHERE `proc_trackerid` = 3979 AND `status` = 'SENT'; -- #CINV-8181 ($327.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 327.94, `balance_due` = 0.00, `customerID` = 745 WHERE `mgptracker_id` = 4682 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 124, `erp_invoice_id` = 3978 WHERE `proc_trackerid` = 3870 AND `status` = 'SENT'; -- #CINV-7904 ($831.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 831.10, `balance_due` = 0.00, `customerID` = 124 WHERE `mgptracker_id` = 4414 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 485, `erp_invoice_id` = 5867 WHERE `proc_trackerid` = 2300 AND `status` = 'SENT'; -- #CINV-5961 ($149.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.20, `balance_due` = 0.00, `customerID` = 485 WHERE `mgptracker_id` = 2523 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 171, `erp_invoice_id` = 5136 WHERE `proc_trackerid` = 2508 AND `status` = 'SENT'; -- #CINV-6711 ($272.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 272.90, `balance_due` = 0.00, `customerID` = 171 WHERE `mgptracker_id` = 3255 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 171, `erp_invoice_id` = 5875 WHERE `proc_trackerid` = 1718 AND `status` = 'Pending'; -- #CINV-5953 ($199.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 199.64, `balance_due` = 0.00, `customerID` = 171 WHERE `mgptracker_id` = 2515 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 171, `erp_invoice_id` = 6771, `pharmacy_name` = 'EL AZAR PHARMACY' WHERE `proc_trackerid` = 811 AND `status` = 'Pending'; -- #CINV-5033 ($299.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 299.04, `balance_due` = 0.00, `customerID` = 171 WHERE `mgptracker_id` = 1618 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 171, `erp_invoice_id` = 6932 WHERE `proc_trackerid` = 625 AND `status` = 'Pending'; -- #CINV-4874 ($194.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 194.46, `balance_due` = 0.00, `customerID` = 171 WHERE `mgptracker_id` = 1457 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 621, `erp_invoice_id` = 3914 WHERE `proc_trackerid` = 3871 AND `status` = 'SENT'; -- #CINV-7968 ($545.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 545.00, `balance_due` = 0.00, `customerID` = 621 WHERE `mgptracker_id` = 4478 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 35, `erp_invoice_id` = 6013 WHERE `proc_trackerid` = 1719 AND `status` = 'Pending'; -- #CINV-5808 ($135.43)
UPDATE `mgp_maintracker` SET `amount_paid` = 135.43, `balance_due` = 0.00, `customerID` = 35 WHERE `mgptracker_id` = 2376 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 3948 WHERE `proc_trackerid` = 4047 AND `status` = 'SENT'; -- #CINV-7934 ($263.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 263.20, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 4444 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 4447 WHERE `proc_trackerid` = 3365 AND `status` = 'SENT'; -- #CINV-7421 ($571.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 571.95, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 3944 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 4984 WHERE `proc_trackerid` = 2926 AND `status` = 'SENT'; -- #CINV-6866 ($854.34)
UPDATE `mgp_maintracker` SET `amount_paid` = 854.34, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 3407 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 5528 WHERE `proc_trackerid` = 2304 AND `status` = 'SENT'; -- #CINV-6305 ($112.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.80, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 2862 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 5542 WHERE `proc_trackerid` = 2303 AND `status` = 'SENT'; -- #CINV-6290 ($457.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 457.10, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 2848 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 5756 WHERE `proc_trackerid` = 2302 AND `status` = 'SENT'; -- #CINV-6072 ($186.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.95, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 2634 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 231, `erp_invoice_id` = 6233 WHERE `proc_trackerid` = 2301 AND `status` = 'SENT'; -- #CINV-5581 ($274.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 274.50, `balance_due` = 0.00, `customerID` = 231 WHERE `mgptracker_id` = 2156 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 96, `erp_invoice_id` = 6572 WHERE `proc_trackerid` = 983 AND `status` = 'Pending'; -- #CINV-5231 ($149.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.60, `balance_due` = 0.00, `customerID` = 96 WHERE `mgptracker_id` = 1817 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5579 WHERE `proc_trackerid` = 2211 AND `status` = 'SENT'; -- #CINV-6253 ($640.26)
UPDATE `mgp_maintracker` SET `amount_paid` = 640.26, `balance_due` = 0.00 WHERE `mgptracker_id` = 2811 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 105, `erp_invoice_id` = 2868, `pharmacy_name` = 'ESSEX PHARMACY AND SURGICAL - A' WHERE `proc_trackerid` = 5090 AND `status` = 'SENT'; -- #CINV-9062 ($315.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 315.36, `balance_due` = 0.00, `customerID` = 105 WHERE `mgptracker_id` = 5526 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 52, `erp_invoice_id` = 4287 WHERE `proc_trackerid` = 3691 AND `status` = 'SENT'; -- #CINV-7588 ($227.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 227.71, `balance_due` = 0.00, `customerID` = 52 WHERE `mgptracker_id` = 4104 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 334, `erp_invoice_id` = 2791 WHERE `proc_trackerid` = 5164 AND `status` = 'SENT'; -- #CINV-9135 ($151.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 151.44, `balance_due` = 0.00, `customerID` = 334 WHERE `mgptracker_id` = 5602 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 334, `erp_invoice_id` = 6142 WHERE `proc_trackerid` = 1625 AND `status` = 'Pending'; -- #CINV-5677 ($147.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 147.04, `balance_due` = 0.00, `customerID` = 334 WHERE `mgptracker_id` = 2247 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 481, `erp_invoice_id` = 5912 WHERE `proc_trackerid` = 1721 AND `status` = 'Pending'; -- #CINV-5914 ($221.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 221.32, `balance_due` = 0.00, `customerID` = 481 WHERE `mgptracker_id` = 2478 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 119, `erp_invoice_id` = 6048 WHERE `proc_trackerid` = 1683 AND `status` = 'Pending'; -- #CINV-5771 ($168.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 168.76, `balance_due` = 0.00, `customerID` = 119 WHERE `mgptracker_id` = 2341 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 649, `erp_invoice_id` = 2822 WHERE `proc_trackerid` = 5091 AND `status` = 'SENT'; -- #CINV-9108 ($408.28)
UPDATE `mgp_maintracker` SET `amount_paid` = 408.28, `balance_due` = 0.00, `customerID` = 649 WHERE `mgptracker_id` = 5571 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 2738 WHERE `proc_trackerid` = 4945 AND `status` = 'SENT'; -- #CINV-9187 ($723.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 723.16, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 5655 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 2993 WHERE `proc_trackerid` = 4818 AND `status` = 'SENT'; -- #CINV-8988 ($643.67)
UPDATE `mgp_maintracker` SET `amount_paid` = 643.67, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 5401 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 3896 WHERE `proc_trackerid` = 3606 AND `status` = 'SENT'; -- #CINV-7986 ($2233.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 2233.50, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 4496 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4099 WHERE `proc_trackerid` = 3499 AND `status` = 'SENT'; -- #CINV-7782 ($552.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 552.94, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 4293 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4292 WHERE `proc_trackerid` = 3306 AND `status` = 'SENT'; -- #CINV-7581 ($492.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 492.95, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 4099 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4518 WHERE `proc_trackerid` = 3107 AND `status` = 'SENT'; -- #CINV-7348 ($589.22)
UPDATE `mgp_maintracker` SET `amount_paid` = 589.22, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3873 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4650 WHERE `proc_trackerid` = 2975 AND `status` = 'SENT'; -- #CINV-7215 ($676.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 676.56, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3741 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4869 WHERE `proc_trackerid` = 2721 AND `status` = 'Pending'; -- #CINV-6986 ($899.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 899.44, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3522 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 4981 WHERE `proc_trackerid` = 2637 AND `status` = 'SENT'; -- #CINV-6870 ($588.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 588.01, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3410 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 5141 WHERE `proc_trackerid` = 2486 AND `status` = 'SENT'; -- #CINV-6705 ($388.79)
UPDATE `mgp_maintracker` SET `amount_paid` = 388.79, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3250 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 5180 WHERE `proc_trackerid` = 2424 AND `status` = 'SENT'; -- #CINV-6664 ($413.57)
UPDATE `mgp_maintracker` SET `amount_paid` = 413.57, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3211 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 5333 WHERE `proc_trackerid` = 2238 AND `status` = 'Pending'; -- #CINV-6508 ($365.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 365.95, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 3057 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6309 WHERE `proc_trackerid` = 1295 AND `status` = 'WEBSITE'; -- #CINV-5500 ($632.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 632.95, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 2080 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6442 WHERE `proc_trackerid` = 1112 AND `status` = 'WEBSITE'; -- #CINV-5362 ($708.57)
UPDATE `mgp_maintracker` SET `amount_paid` = 708.57, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 1947 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6640 WHERE `proc_trackerid` = 988 AND `status` = 'WEBSITE'; -- #CINV-5162 ($668.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 668.71, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 1747 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 341, `erp_invoice_id` = 6783 WHERE `proc_trackerid` = 920 AND `status` = 'Pending'; -- #CINV-5021 ($778.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 778.73, `balance_due` = 0.00, `customerID` = 341 WHERE `mgptracker_id` = 1606 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6546 WHERE `proc_trackerid` = 976 AND `status` = 'Pending'; -- #CINV-5258 ($361.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 361.40, `balance_due` = 0.00 WHERE `mgptracker_id` = 1843 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6910, `pharmacy_name` = 'FAMILY DRUGS CENTER' WHERE `proc_trackerid` = 921 AND `status` = 'Pending'; -- #CINV-4894 ($786.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 786.25, `balance_due` = 0.00 WHERE `mgptracker_id` = 1479 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 28, `erp_invoice_id` = 3965 WHERE `proc_trackerid` = 3905 AND `status` = 'SENT'; -- #CINV-7917 ($322.98)
UPDATE `mgp_maintracker` SET `amount_paid` = 322.98, `balance_due` = 0.00, `customerID` = 28 WHERE `mgptracker_id` = 4427 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 528, `erp_invoice_id` = 4778 WHERE `proc_trackerid` = 3171 AND `status` = 'SENT'; -- #CINV-7083 ($135.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 135.10, `balance_due` = 0.00, `customerID` = 528 WHERE `mgptracker_id` = 3613 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 528, `erp_invoice_id` = 5587 WHERE `proc_trackerid` = 2306 AND `status` = 'SENT'; -- #CINV-6243 ($152.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 152.58, `balance_due` = 0.00, `customerID` = 528 WHERE `mgptracker_id` = 2803 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 445, `erp_invoice_id` = 5198 WHERE `proc_trackerid` = 2645 AND `status` = 'SENT'; -- #CINV-6646 ($181.39)
UPDATE `mgp_maintracker` SET `amount_paid` = 181.39, `balance_due` = 0.00, `customerID` = 445 WHERE `mgptracker_id` = 3193 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 269, `erp_invoice_id` = 5320 WHERE `proc_trackerid` = 2509 AND `status` = 'SENT'; -- #CINV-6521 ($213.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 213.45, `balance_due` = 0.00, `customerID` = 269 WHERE `mgptracker_id` = 3070 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 232, `erp_invoice_id` = 5505 WHERE `proc_trackerid` = 2276 AND `status` = 'SENT'; -- #CINV-6329 ($118.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.90, `balance_due` = 0.00, `customerID` = 232 WHERE `mgptracker_id` = 2885 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 277, `erp_invoice_id` = 4945 WHERE `proc_trackerid` = 3106 AND `status` = 'SENT'; -- #CINV-6906 ($114.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 114.60, `balance_due` = 0.00, `customerID` = 277 WHERE `mgptracker_id` = 3446 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 46, `erp_invoice_id` = 2681 WHERE `proc_trackerid` = 5118 AND `status` = 'SENT'; -- #CINV-9251 ($141.59)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.59, `balance_due` = 0.00, `customerID` = 46 WHERE `mgptracker_id` = 5712 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 46, `erp_invoice_id` = 4976 WHERE `proc_trackerid` = 2646 AND `status` = 'SENT'; -- #CINV-6875 ($120.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 120.05, `balance_due` = 0.00, `customerID` = 46 WHERE `mgptracker_id` = 3415 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 352, `erp_invoice_id` = 4989 WHERE `proc_trackerid` = 2659 AND `status` = 'SENT'; -- #CINV-6861 ($711.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 711.10, `balance_due` = 0.00, `customerID` = 352 WHERE `mgptracker_id` = 3402 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 140, `erp_invoice_id` = 6607 WHERE `proc_trackerid` = 996 AND `status` = 'Pending'; -- #CINV-5195 ($164.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 164.86, `balance_due` = 0.00, `customerID` = 140 WHERE `mgptracker_id` = 1780 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 167, `erp_invoice_id` = 3219 WHERE `proc_trackerid` = 5064 AND `status` = 'SENT'; -- #CINV-8704 ($351.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 351.64, `balance_due` = 0.00, `customerID` = 167 WHERE `mgptracker_id` = 5175 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 167, `erp_invoice_id` = 5605 WHERE `proc_trackerid` = 2212 AND `status` = 'SENT'; -- #CINV-6227 ($144.08)
UPDATE `mgp_maintracker` SET `amount_paid` = 144.08, `balance_due` = 0.00, `customerID` = 167 WHERE `mgptracker_id` = 2785 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 523, `erp_invoice_id` = 4400 WHERE `proc_trackerid` = 3491 AND `status` = 'Pending'; -- #CINV-7471 ($396.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 396.50, `balance_due` = 0.00, `customerID` = 523 WHERE `mgptracker_id` = 3991 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5612 WHERE `proc_trackerid` = 2532 AND `status` = 'SENT'; -- #CINV-6220 ($194.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 194.25, `balance_due` = 0.00, `customerID` = 523 WHERE `mgptracker_id` = 2778 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 213, `erp_invoice_id` = 4463 WHERE `proc_trackerid` = 3358 AND `status` = 'SENT'; -- #CINV-7406 ($168.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 168.10, `balance_due` = 0.00, `customerID` = 213 WHERE `mgptracker_id` = 3928 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 213, `erp_invoice_id` = 5514 WHERE `proc_trackerid` = 2278 AND `status` = 'SENT'; -- #CINV-6321 ($260.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 260.50, `balance_due` = 0.00, `customerID` = 213 WHERE `mgptracker_id` = 2876 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 308, `erp_invoice_id` = 5367 WHERE `proc_trackerid` = 2558 AND `status` = 'SENT'; -- #CINV-6473 ($125.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.35, `balance_due` = 0.00, `customerID` = 308 WHERE `mgptracker_id` = 3023 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 308, `erp_invoice_id` = 6050 WHERE `proc_trackerid` = 1684 AND `status` = 'Pending'; -- #CINV-5769 ($133.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 133.15, `balance_due` = 0.00, `customerID` = 308 WHERE `mgptracker_id` = 2339 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 836, `erp_invoice_id` = 2810 WHERE `proc_trackerid` = 4861 AND `status` = 'SENT'; -- #CINV-9117 ($266.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 266.90, `balance_due` = 0.00, `customerID` = 836 WHERE `mgptracker_id` = 5583 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 309, `erp_invoice_id` = 2576 WHERE `proc_trackerid` = 5165 AND `status` = 'SENT'; -- #CINV-9353 ($143.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 143.94, `balance_due` = 0.00, `customerID` = 309 WHERE `mgptracker_id` = 5813 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 309, `erp_invoice_id` = 5103 WHERE `proc_trackerid` = 2520 AND `status` = 'SENT'; -- #CINV-6744 ($143.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 143.80, `balance_due` = 0.00, `customerID` = 309 WHERE `mgptracker_id` = 3288 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 309, `erp_invoice_id` = 6353 WHERE `proc_trackerid` = 1256 AND `status` = 'Pending'; -- #CINV-5456 ($142.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 142.75, `balance_due` = 0.00, `customerID` = 309 WHERE `mgptracker_id` = 2036 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 309, `erp_invoice_id` = 6941, `pharmacy_name` = 'GONZALEZ PHARMACY' WHERE `proc_trackerid` = 618 AND `status` = 'Pending'; -- #CINV-4864 ($139.81)
UPDATE `mgp_maintracker` SET `amount_paid` = 139.81, `balance_due` = 0.00, `customerID` = 309 WHERE `mgptracker_id` = 1448 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6461 WHERE `proc_trackerid` = 1091 AND `status` = 'WEBSITE'; -- #CINV-5343 ($942.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 942.49, `balance_due` = 0.00, `customerID` = 410 WHERE `mgptracker_id` = 1928 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 20, `erp_invoice_id` = 6057 WHERE `proc_trackerid` = 1685 AND `status` = 'Pending'; -- #CINV-5762 ($282.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 282.00, `balance_due` = 0.00, `customerID` = 20 WHERE `mgptracker_id` = 2332 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 113, `erp_invoice_id` = 6674 WHERE `proc_trackerid` = 997 AND `status` = 'Pending'; -- #CINV-5128 ($297.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 297.10, `balance_due` = 0.00, `customerID` = 113 WHERE `mgptracker_id` = 1713 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 37, `erp_invoice_id` = 3799 WHERE `proc_trackerid` = 4035 AND `status` = 'SENT'; -- #CINV-8089 ($322.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 322.86, `balance_due` = 0.00, `customerID` = 37 WHERE `mgptracker_id` = 4593 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 37, `erp_invoice_id` = 4340 WHERE `proc_trackerid` = 3508 AND `status` = 'SENT'; -- #CINV-7534 ($169.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.95, `balance_due` = 0.00, `customerID` = 37 WHERE `mgptracker_id` = 4051 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 37, `erp_invoice_id` = 5174 WHERE `proc_trackerid` = 2647 AND `status` = 'SENT'; -- #CINV-6672 ($92.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 92.45, `balance_due` = 0.00, `customerID` = 37 WHERE `mgptracker_id` = 3217 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 37, `erp_invoice_id` = 6252 WHERE `proc_trackerid` = 1459 AND `status` = 'Pending'; -- #CINV-5562 ($195.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.10, `balance_due` = 0.00, `customerID` = 37 WHERE `mgptracker_id` = 2137 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 37, `erp_invoice_id` = 6372 WHERE `proc_trackerid` = 1297 AND `status` = 'Pending'; -- #CINV-5437 ($116.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 116.20, `balance_due` = 0.00, `customerID` = 37 WHERE `mgptracker_id` = 2017 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 449, `erp_invoice_id` = 4028 WHERE `proc_trackerid` = 3892 AND `status` = 'SENT'; -- #CINV-7854 ($822.03)
UPDATE `mgp_maintracker` SET `amount_paid` = 822.03, `balance_due` = 0.00, `customerID` = 449 WHERE `mgptracker_id` = 4364 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 449, `erp_invoice_id` = 4304 WHERE `proc_trackerid` = 3509 AND `status` = 'SENT'; -- #CINV-7570 ($855.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 855.35, `balance_due` = 0.00, `customerID` = 449 WHERE `mgptracker_id` = 4087 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 449, `erp_invoice_id` = 5550 WHERE `proc_trackerid` = 2510 AND `status` = 'SENT'; -- #CINV-6282 ($225.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 225.62, `balance_due` = 0.00, `customerID` = 449 WHERE `mgptracker_id` = 2840 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2879 WHERE `proc_trackerid` = 5092 AND `status` = 'SENT'; -- #CINV-9048 ($384.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 384.15, `balance_due` = 0.00 WHERE `mgptracker_id` = 5515 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5420 WHERE `proc_trackerid` = 2279 AND `status` = 'SENT'; -- #CINV-6418 ($445.84)
UPDATE `mgp_maintracker` SET `amount_paid` = 445.84, `balance_due` = 0.00 WHERE `mgptracker_id` = 2970 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 555, `erp_invoice_id` = 4979 WHERE `proc_trackerid` = 2803 AND `status` = 'SENT'; -- #CINV-6872 ($172.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 172.55, `balance_due` = 0.00, `customerID` = 555 WHERE `mgptracker_id` = 3412 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 555, `erp_invoice_id` = 5010 WHERE `proc_trackerid` = 2802 AND `status` = 'SENT'; -- #CINV-6840 ($506.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 506.20, `balance_due` = 0.00, `customerID` = 555 WHERE `mgptracker_id` = 3381 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 555, `erp_invoice_id` = 5162 WHERE `proc_trackerid` = 2569 AND `status` = 'SENT'; -- #CINV-6684 ($138.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 138.20, `balance_due` = 0.00, `customerID` = 555 WHERE `mgptracker_id` = 3229 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 555, `erp_invoice_id` = 5209 WHERE `proc_trackerid` = 2501 AND `status` = 'SENT'; -- #CINV-6635 ($24.48)
UPDATE `mgp_maintracker` SET `amount_paid` = 24.48, `balance_due` = 0.00, `customerID` = 555 WHERE `mgptracker_id` = 3182 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 574, `erp_invoice_id` = 5029 WHERE `proc_trackerid` = 2691 AND `status` = 'SENT'; -- #CINV-6821 ($117.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 117.90, `balance_due` = 0.00, `customerID` = 574 WHERE `mgptracker_id` = 3362 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5185 WHERE `proc_trackerid` = 2533 AND `status` = 'SENT'; -- #CINV-6659 ($117.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 117.90, `balance_due` = 0.00, `customerID` = 574 WHERE `mgptracker_id` = 3206 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 596, `erp_invoice_id` = 5061 WHERE `proc_trackerid` = 2770 AND `status` = 'SENT'; -- #CINV-6788 ($97.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 97.35, `balance_due` = 0.00, `customerID` = 596 WHERE `mgptracker_id` = 3330 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 451, `erp_invoice_id` = 2814 WHERE `proc_trackerid` = 4955 AND `status` = 'SENT'; -- #CINV-9113 ($150.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 150.38, `balance_due` = 0.00, `customerID` = 451 WHERE `mgptracker_id` = 5579 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 451, `erp_invoice_id` = 3132 WHERE `proc_trackerid` = 4954 AND `status` = 'SENT'; -- #CINV-8791 ($154.72)
UPDATE `mgp_maintracker` SET `amount_paid` = 154.72, `balance_due` = 0.00, `customerID` = 451 WHERE `mgptracker_id` = 5261 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 451, `erp_invoice_id` = 5347 WHERE `proc_trackerid` = 2521 AND `status` = 'SENT'; -- #CINV-6494 ($154.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 154.40, `balance_due` = 0.00, `customerID` = 451 WHERE `mgptracker_id` = 3043 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 451, `erp_invoice_id` = 5552 WHERE `proc_trackerid` = 2213 AND `status` = 'SENT'; -- #CINV-6280 ($148.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 148.35, `balance_due` = 0.00, `customerID` = 451 WHERE `mgptracker_id` = 2838 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 42, `erp_invoice_id` = 5925, `pharmacy_name` = 'HEALTH AID DRUGS INC' WHERE `proc_trackerid` = 1686 AND `status` = 'Pending'; -- #CINV-5901 ($211.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 211.58, `balance_due` = 0.00, `customerID` = 42 WHERE `mgptracker_id` = 2465 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 187, `erp_invoice_id` = 6990, `pharmacy_name` = 'HEALTH MART PHARMACY' WHERE `proc_trackerid` = 535 AND `status` = 'Pending'; -- #CINV4814 ($495.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 495.20, `balance_due` = 0.00, `customerID` = 187 WHERE `mgptracker_id` = 1399 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4930 WHERE `proc_trackerid` = 2701 AND `status` = 'SENT'; -- #CINV-6920 ($286.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 286.80, `balance_due` = 0.00 WHERE `mgptracker_id` = 3462 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 577, `erp_invoice_id` = 4459 WHERE `proc_trackerid` = 3510 AND `status` = 'SENT'; -- #CINV-7410 ($246.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 246.10, `balance_due` = 0.00, `customerID` = 577 WHERE `mgptracker_id` = 3932 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 651, `erp_invoice_id` = 4497 WHERE `proc_trackerid` = 3367 AND `status` = 'SENT'; -- #CINV-7369 ($180.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 180.30, `balance_due` = 0.00, `customerID` = 651 WHERE `mgptracker_id` = 3894 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2590 WHERE `proc_trackerid` = 5119 AND `status` = 'SENT'; -- #CINV-9339 ($198.78)
UPDATE `mgp_maintracker` SET `amount_paid` = 198.78, `balance_due` = 0.00 WHERE `mgptracker_id` = 5799 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 283, `erp_invoice_id` = 4019 WHERE `proc_trackerid` = 3874 AND `status` = 'SENT'; -- #CINV-7863 ($720.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 720.00, `balance_due` = 0.00, `customerID` = 283 WHERE `mgptracker_id` = 4373 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5298 WHERE `proc_trackerid` = 2534 AND `status` = 'SENT'; -- #CINV-6543 ($240.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 240.00, `balance_due` = 0.00, `customerID` = 283 WHERE `mgptracker_id` = 3092 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5093 WHERE `proc_trackerid` = 2535 AND `status` = 'SENT'; -- #CINV-6756 ($454.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 454.00, `balance_due` = 0.00, `customerID` = 518 WHERE `mgptracker_id` = 3298 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 203, `erp_invoice_id` = 6017 WHERE `proc_trackerid` = 1722 AND `status` = 'Pending'; -- #CINV-5805 ($296.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 296.45, `balance_due` = 0.00, `customerID` = 203 WHERE `mgptracker_id` = 2372 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2756 WHERE `proc_trackerid` = 5012 AND `status` = 'SENT'; -- #CINV-9171 ($452.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 452.45, `balance_due` = 0.00 WHERE `mgptracker_id` = 5637 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4034, `pharmacy_name` = 'HK PHARMACY' WHERE `proc_trackerid` = 3674 AND `status` = 'SENT'; -- #CINV-7848 ($593.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 593.10, `balance_due` = 0.00 WHERE `mgptracker_id` = 4358 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 86, `erp_invoice_id` = 6089 WHERE `proc_trackerid` = 1687 AND `status` = 'Pending'; -- #CINV-5730 ($205.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.05, `balance_due` = 0.00, `customerID` = 86 WHERE `mgptracker_id` = 2300 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 310, `erp_invoice_id` = 4781 WHERE `proc_trackerid` = 2907 AND `status` = 'SENT'; -- #CINV-7080 ($291.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.10, `balance_due` = 0.00, `customerID` = 310 WHERE `mgptracker_id` = 3610 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 310, `erp_invoice_id` = 4871 WHERE `proc_trackerid` = 2906 AND `status` = 'SENT'; -- #CINV-6984 ($153.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 153.60, `balance_due` = 0.00, `customerID` = 310 WHERE `mgptracker_id` = 3520 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 310, `erp_invoice_id` = 6590 WHERE `proc_trackerid` = 998 AND `status` = 'Pending'; -- #CINV-5214 ($121.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 121.90, `balance_due` = 0.00, `customerID` = 310 WHERE `mgptracker_id` = 1799 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 310, `erp_invoice_id` = 6970 WHERE `proc_trackerid` = 645 AND `status` = 'Pending'; -- #CINV-4834 ($172.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 172.25, `balance_due` = 0.00, `customerID` = 310 WHERE `mgptracker_id` = 1419 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 443, `erp_invoice_id` = 3124 WHERE `proc_trackerid` = 4707 AND `status` = 'SENT'; -- #CINV-8800 ($435.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.35, `balance_due` = 0.00, `customerID` = 443 WHERE `mgptracker_id` = 5270 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5236 WHERE `proc_trackerid` = 2536 AND `status` = 'SENT'; -- #CINV-6608 ($452.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 452.10, `balance_due` = 0.00, `customerID` = 443 WHERE `mgptracker_id` = 3155 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 492, `erp_invoice_id` = 5207 WHERE `proc_trackerid` = 2522 AND `status` = 'SENT'; -- #CINV-6637 ($155.96)
UPDATE `mgp_maintracker` SET `amount_paid` = 155.96, `balance_due` = 0.00, `customerID` = 492 WHERE `mgptracker_id` = 3184 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 68, `erp_invoice_id` = 6035 WHERE `proc_trackerid` = 1689 AND `status` = 'Pending'; -- #CINV-5784 ($182.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 182.60, `balance_due` = 0.00, `customerID` = 68 WHERE `mgptracker_id` = 2354 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 68, `erp_invoice_id` = 6673 WHERE `proc_trackerid` = 980 AND `status` = 'Pending'; -- #CINV-5129 ($283.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 283.55, `balance_due` = 0.00, `customerID` = 68 WHERE `mgptracker_id` = 1714 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3935 WHERE `proc_trackerid` = 4036 AND `status` = 'SENT'; -- #CINV-7947 ($250.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 250.70, `balance_due` = 0.00 WHERE `mgptracker_id` = 4457 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 696, `erp_invoice_id` = 3815 WHERE `proc_trackerid` = 4037 AND `status` = 'SENT'; -- #CINV-8071 ($403.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 403.70, `balance_due` = 0.00, `customerID` = 696 WHERE `mgptracker_id` = 4577 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 675, `erp_invoice_id` = 2606 WHERE `proc_trackerid` = 5121 AND `status` = 'SENT'; -- #CINV-9324 ($268.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.69, `balance_due` = 0.00, `customerID` = 675 WHERE `mgptracker_id` = 5785 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 646, `erp_invoice_id` = 4000 WHERE `proc_trackerid` = 4038 AND `status` = 'SENT'; -- #CINV-7882 ($148.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 148.91, `balance_due` = 0.00, `customerID` = 646 WHERE `mgptracker_id` = 4392 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6694 WHERE `proc_trackerid` = 999 AND `status` = 'Pending'; -- #CINV-5108 ($212.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 212.18, `balance_due` = 0.00 WHERE `mgptracker_id` = 1693 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4258, `pharmacy_name` = 'JOHNS PHARMACY' WHERE `proc_trackerid` = 3361 AND `status` = 'SENT'; -- #CINV-7617 ($188.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 188.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 4133 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 725, `erp_invoice_id` = 3869 WHERE `proc_trackerid` = 3825 AND `status` = 'SENT'; -- #CINV-8016 ($268.68)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.68, `balance_due` = 0.00, `customerID` = 725 WHERE `mgptracker_id` = 4523 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 725, `erp_invoice_id` = 3891 WHERE `proc_trackerid` = 3755 AND `status` = 'SENT'; -- #CINV-7993 ($151.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 151.80, `balance_due` = 0.00, `customerID` = 725 WHERE `mgptracker_id` = 4501 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5074 WHERE `proc_trackerid` = 2560 AND `status` = 'SENT'; -- #CINV-6775 ($230.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 230.64, `balance_due` = 0.00, `customerID` = 181 WHERE `mgptracker_id` = 3317 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6849 WHERE `proc_trackerid` = 659 AND `status` = 'Pending'; -- #CINV-4954 ($299.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 299.73, `balance_due` = 0.00, `customerID` = 181 WHERE `mgptracker_id` = 1540 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 233, `erp_invoice_id` = 6755 WHERE `proc_trackerid` = 987 AND `status` = 'Pending'; -- #CINV-5049 ($338.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 338.95, `balance_due` = 0.00, `customerID` = 233 WHERE `mgptracker_id` = 1634 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5442 WHERE `proc_trackerid` = 2511 AND `status` = 'SENT'; -- #CINV-6395 ($175.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 175.75, `balance_due` = 0.00 WHERE `mgptracker_id` = 2948 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 728, `erp_invoice_id` = 3853 WHERE `proc_trackerid` = 3716 AND `status` = 'SENT'; -- #CINV-8038 ($270.03)
UPDATE `mgp_maintracker` SET `amount_paid` = 270.03, `balance_due` = 0.00, `customerID` = 728 WHERE `mgptracker_id` = 4539 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 845, `erp_invoice_id` = 2609 WHERE `proc_trackerid` = 5142 AND `status` = 'SENT'; -- #CINV-9322 ($282.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 282.46, `balance_due` = 0.00, `customerID` = 845 WHERE `mgptracker_id` = 5782 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 845, `erp_invoice_id` = 2715 WHERE `proc_trackerid` = 5079 AND `status` = 'SENT'; -- #CINV-9220 ($118.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.45, `balance_due` = 0.00, `customerID` = 845 WHERE `mgptracker_id` = 5678 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 629, `erp_invoice_id` = 3852 WHERE `proc_trackerid` = 3879 AND `status` = 'SENT'; -- #CINV-8033 ($449.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 449.50, `balance_due` = 0.00, `customerID` = 629 WHERE `mgptracker_id` = 4540 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 629, `erp_invoice_id` = 4154 WHERE `proc_trackerid` = 3512 AND `status` = 'SENT'; -- #CINV-7725 ($381.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 381.12, `balance_due` = 0.00, `customerID` = 629 WHERE `mgptracker_id` = 4238 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 775, `erp_invoice_id` = 2913 WHERE `proc_trackerid` = 5104 AND `status` = 'SENT'; -- #CINV-9016 ($114.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 114.88, `balance_due` = 0.00, `customerID` = 775 WHERE `mgptracker_id` = 5481 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 85, `erp_invoice_id` = 4529 WHERE `proc_trackerid` = 3362 AND `status` = 'SENT'; -- #CINV-7337 ($1254.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 1254.10, `balance_due` = 0.00, `customerID` = 85 WHERE `mgptracker_id` = 3862 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4142 WHERE `proc_trackerid` = 3514 AND `status` = 'SENT'; -- #CINV-7737 ($130.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.25, `balance_due` = 0.00, `customerID` = 618 WHERE `mgptracker_id` = 4250 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4243 WHERE `proc_trackerid` = 3513 AND `status` = 'SENT'; -- #CINV-7632 ($103.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 103.55, `balance_due` = 0.00, `customerID` = 618 WHERE `mgptracker_id` = 4148 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5115 WHERE `proc_trackerid` = 2512 AND `status` = 'SENT'; -- #CINV-6733 ($293.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 293.15, `balance_due` = 0.00 WHERE `mgptracker_id` = 3276 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5992 WHERE `proc_trackerid` = 1690 AND `status` = 'Pending'; -- #CINV-5833 ($291.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 2397 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6686, `pharmacy_name` = 'LAGRANGE PHARMACY, INC' WHERE `proc_trackerid` = 1033 AND `status` = 'Pending'; -- #CINV-5116 ($160.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 160.10, `balance_due` = 0.00 WHERE `mgptracker_id` = 1701 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6696, `pharmacy_name` = 'LANDMARK PHARMACY' WHERE `proc_trackerid` = 1029 AND `status` = 'Pending'; -- #CINV-5105 ($557.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 557.88, `balance_due` = 0.00 WHERE `mgptracker_id` = 1691 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 217, `erp_invoice_id` = 5182 WHERE `proc_trackerid` = 2503 AND `status` = 'SENT'; -- #CINV-6662 ($424.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 424.65, `balance_due` = 0.00, `customerID` = 217 WHERE `mgptracker_id` = 3209 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 217, `erp_invoice_id` = 5441 WHERE `proc_trackerid` = 2502 AND `status` = 'SENT'; -- #CINV-6396 ($197.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 197.00, `balance_due` = 0.00, `customerID` = 217 WHERE `mgptracker_id` = 2949 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6600, `pharmacy_name` = 'LANGE\'S PHARMACY' WHERE `proc_trackerid` = 1031 AND `status` = 'Pending'; -- #CINV-5202 ($130.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.40, `balance_due` = 0.00 WHERE `mgptracker_id` = 1787 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 303, `erp_invoice_id` = 5493 WHERE `proc_trackerid` = 2280 AND `status` = 'SENT'; -- #CINV-6340 ($173.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 173.10, `balance_due` = 0.00, `customerID` = 303 WHERE `mgptracker_id` = 2897 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 303, `erp_invoice_id` = 5903 WHERE `proc_trackerid` = 1691 AND `status` = 'Pending'; -- #CINV-5922 ($142.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 142.32, `balance_due` = 0.00, `customerID` = 303 WHERE `mgptracker_id` = 2487 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 698, `erp_invoice_id` = 4115 WHERE `proc_trackerid` = 3516 AND `status` = 'SENT'; -- #CINV-7766 ($208.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 208.60, `balance_due` = 0.00, `customerID` = 698 WHERE `mgptracker_id` = 4277 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 698, `erp_invoice_id` = 4188 WHERE `proc_trackerid` = 3515 AND `status` = 'SENT'; -- #CINV-7690 ($130.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.25, `balance_due` = 0.00, `customerID` = 698 WHERE `mgptracker_id` = 4203 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 561, `erp_invoice_id` = 5305 WHERE `proc_trackerid` = 2281 AND `status` = 'SENT'; -- #CINV-6536 ($103.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 103.30, `balance_due` = 0.00, `customerID` = 561 WHERE `mgptracker_id` = 3085 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 402, `erp_invoice_id` = 6016 WHERE `proc_trackerid` = 1692 AND `status` = 'Pending'; -- #CINV-5806 ($124.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 124.45, `balance_due` = 0.00, `customerID` = 402 WHERE `mgptracker_id` = 2373 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 730, `erp_invoice_id` = 3838 WHERE `proc_trackerid` = 3717 AND `status` = 'Pending'; -- #CINV-8051 ($456.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 456.80, `balance_due` = 0.00, `customerID` = 730 WHERE `mgptracker_id` = 4554 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4009 WHERE `proc_trackerid` = 3607 AND `status` = 'SENT'; -- #CINV-7873 ($288.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 288.01, `balance_due` = 0.00 WHERE `mgptracker_id` = 4383 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 498, `erp_invoice_id` = 5051 WHERE `proc_trackerid` = 2648 AND `status` = 'SENT'; -- #CINV-6799 ($261.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 261.12, `balance_due` = 0.00, `customerID` = 498 WHERE `mgptracker_id` = 3340 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 475, `erp_invoice_id` = 5062 WHERE `proc_trackerid` = 2563 AND `status` = 'SENT'; -- #CINV-6789 ($152.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 152.35, `balance_due` = 0.00, `customerID` = 475 WHERE `mgptracker_id` = 3329 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 475, `erp_invoice_id` = 5130 WHERE `proc_trackerid` = 2561 AND `status` = 'SENT'; -- #CINV-6717 ($320.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 320.91, `balance_due` = 0.00, `customerID` = 475 WHERE `mgptracker_id` = 3261 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 475, `erp_invoice_id` = 5960 WHERE `proc_trackerid` = 1652 AND `status` = 'Pending'; -- #CINV-5865 ($141.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.05, `balance_due` = 0.00, `customerID` = 475 WHERE `mgptracker_id` = 2430 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 490, `erp_invoice_id` = 4734 WHERE `proc_trackerid` = 3004 AND `status` = 'SENT'; -- #CINV-7126 ($162.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.25, `balance_due` = 0.00, `customerID` = 490 WHERE `mgptracker_id` = 3657 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 490, `erp_invoice_id` = 5063 WHERE `proc_trackerid` = 2713 AND `status` = 'SENT'; -- #CINV-6787 ($162.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.25, `balance_due` = 0.00, `customerID` = 490 WHERE `mgptracker_id` = 3328 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 490, `erp_invoice_id` = 5181 WHERE `proc_trackerid` = 2570 AND `status` = 'SENT'; -- #CINV-6663 ($162.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 162.25, `balance_due` = 0.00, `customerID` = 490 WHERE `mgptracker_id` = 3210 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 490, `erp_invoice_id` = 5466 WHERE `proc_trackerid` = 2239 AND `status` = 'Pending'; -- #CINV-6367 ($140.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 140.60, `balance_due` = 0.00, `customerID` = 490 WHERE `mgptracker_id` = 2924 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2988 WHERE `proc_trackerid` = 5014 AND `status` = 'Pending'; -- #CINV-8939 ($205.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.66, `balance_due` = 0.00 WHERE `mgptracker_id` = 5406 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 855, `erp_invoice_id` = 2596 WHERE `proc_trackerid` = 5122 AND `status` = 'SENT'; -- #CINV-9332 ($439.61)
UPDATE `mgp_maintracker` SET `amount_paid` = 439.61, `balance_due` = 0.00, `customerID` = 855 WHERE `mgptracker_id` = 5792 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 17, `erp_invoice_id` = 3301 WHERE `proc_trackerid` = 4746 AND `status` = 'SENT'; -- #CINV-8617 ($129.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.65, `balance_due` = 0.00, `customerID` = 17 WHERE `mgptracker_id` = 5093 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 924, `erp_invoice_id` = 2839, `pharmacy_name` = 'LUCYS PHARMACY' WHERE `proc_trackerid` = 5065 AND `status` = 'SENT'; -- #CINV-9091 ($155.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 155.87, `balance_due` = 0.00, `customerID` = 924 WHERE `mgptracker_id` = 5555 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 540, `erp_invoice_id` = 3876 WHERE `proc_trackerid` = 3779 AND `status` = 'SENT'; -- #CINV-8009 ($261.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 261.44, `balance_due` = 0.00, `customerID` = 540 WHERE `mgptracker_id` = 4516 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 540, `erp_invoice_id` = 4063 WHERE `proc_trackerid` = 3778 AND `status` = 'SENT'; -- #CINV-7819 ($170.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 170.25, `balance_due` = 0.00, `customerID` = 540 WHERE `mgptracker_id` = 4329 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 540, `erp_invoice_id` = 4136 WHERE `proc_trackerid` = 3518 AND `status` = 'SENT'; -- #CINV-7744 ($170.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 170.25, `balance_due` = 0.00, `customerID` = 540 WHERE `mgptracker_id` = 4256 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 540, `erp_invoice_id` = 4165 WHERE `proc_trackerid` = 3517 AND `status` = 'SENT'; -- #CINV-7712 ($170.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 170.25, `balance_due` = 0.00, `customerID` = 540 WHERE `mgptracker_id` = 4227 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 557, `erp_invoice_id` = 3256 WHERE `proc_trackerid` = 5123 AND `status` = 'SENT'; -- #CINV-8666 ($501.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 501.40, `balance_due` = 0.00, `customerID` = 557 WHERE `mgptracker_id` = 5138 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 557, `erp_invoice_id` = 4407 WHERE `proc_trackerid` = 3675 AND `status` = 'SENT'; -- #CINV-7464 ($617.11)
UPDATE `mgp_maintracker` SET `amount_paid` = 617.11, `balance_due` = 0.00, `customerID` = 557 WHERE `mgptracker_id` = 3984 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 557, `erp_invoice_id` = 4737 WHERE `proc_trackerid` = 3271 AND `status` = 'SENT'; -- #CINV-7124 ($293.48)
UPDATE `mgp_maintracker` SET `amount_paid` = 293.48, `balance_due` = 0.00, `customerID` = 557 WHERE `mgptracker_id` = 3654 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 557, `erp_invoice_id` = 5339 WHERE `proc_trackerid` = 2714 AND `status` = 'SENT'; -- #CINV-6502 ($198.79)
UPDATE `mgp_maintracker` SET `amount_paid` = 198.79, `balance_due` = 0.00, `customerID` = 557 WHERE `mgptracker_id` = 3051 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 690, `erp_invoice_id` = 3929 WHERE `proc_trackerid` = 3827 AND `status` = 'SENT'; -- #CINV-7953 ($133.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 133.00, `balance_due` = 0.00, `customerID` = 690 WHERE `mgptracker_id` = 4463 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 690, `erp_invoice_id` = 4245 WHERE `proc_trackerid` = 3826 AND `status` = 'SENT'; -- #CINV-7630 ($133.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 133.35, `balance_due` = 0.00, `customerID` = 690 WHERE `mgptracker_id` = 4146 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 332, `erp_invoice_id` = 5040 WHERE `proc_trackerid` = 2590 AND `status` = 'SENT'; -- #CINV-6812 ($195.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.30, `balance_due` = 0.00, `customerID` = 332 WHERE `mgptracker_id` = 3351 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 332, `erp_invoice_id` = 5344 WHERE `proc_trackerid` = 2513 AND `status` = 'SENT'; -- #CINV-6497 ($202.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 202.20, `balance_due` = 0.00, `customerID` = 332 WHERE `mgptracker_id` = 3046 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2664 WHERE `proc_trackerid` = 5105 AND `status` = 'SENT'; -- #CINV-9281 ($358.82)
UPDATE `mgp_maintracker` SET `amount_paid` = 358.82, `balance_due` = 0.00, `customerID` = 852 WHERE `mgptracker_id` = 5729 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3137 WHERE `proc_trackerid` = 5048 AND `status` = 'SENT'; -- #CINV-8786 ($497.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 497.71, `balance_due` = 0.00, `customerID` = 466 WHERE `mgptracker_id` = 5256 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4052 WHERE `proc_trackerid` = 3953 AND `status` = 'SENT'; -- #CINV-7830 ($191.52)
UPDATE `mgp_maintracker` SET `amount_paid` = 191.52, `balance_due` = 0.00 WHERE `mgptracker_id` = 4340 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 369, `erp_invoice_id` = 5304 WHERE `proc_trackerid` = 2523 AND `status` = 'SENT'; -- #CINV-6537 ($170.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 170.60, `balance_due` = 0.00, `customerID` = 369 WHERE `mgptracker_id` = 3086 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 569, `erp_invoice_id` = 2545 WHERE `proc_trackerid` = 5166 AND `status` = 'SENT'; -- #CINV-9384 ($494.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 494.69, `balance_due` = 0.00, `customerID` = 569 WHERE `mgptracker_id` = 5843 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 569, `erp_invoice_id` = 4470 WHERE `proc_trackerid` = 3405 AND `status` = 'SENT'; -- #CINV-7396 ($758.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 758.27, `balance_due` = 0.00, `customerID` = 569 WHERE `mgptracker_id` = 3921 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 569, `erp_invoice_id` = 4690 WHERE `proc_trackerid` = 3174 AND `status` = 'SENT'; -- #CINV-7175 ($432.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 432.91, `balance_due` = 0.00, `customerID` = 569 WHERE `mgptracker_id` = 3701 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 569, `erp_invoice_id` = 5037 WHERE `proc_trackerid` = 2661 AND `status` = 'SENT'; -- #CINV-6813 ($747.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 747.42, `balance_due` = 0.00, `customerID` = 569 WHERE `mgptracker_id` = 3354 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 569, `erp_invoice_id` = 5246 WHERE `proc_trackerid` = 2448 AND `status` = 'SENT'; -- #CINV-6596 ($315.84)
UPDATE `mgp_maintracker` SET `amount_paid` = 315.84, `balance_due` = 0.00, `customerID` = 569 WHERE `mgptracker_id` = 3145 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 267, `erp_invoice_id` = 3968 WHERE `proc_trackerid` = 3906 AND `status` = 'SENT'; -- #CINV-7914 ($1157.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 1157.25, `balance_due` = 0.00, `customerID` = 267 WHERE `mgptracker_id` = 4424 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 267, `erp_invoice_id` = 5839 WHERE `proc_trackerid` = 2282 AND `status` = 'SENT'; -- #CINV-5989 ($395.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 395.25, `balance_due` = 0.00, `customerID` = 267 WHERE `mgptracker_id` = 2551 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 331, `erp_invoice_id` = 3740 WHERE `proc_trackerid` = 3907 AND `status` = 'SENT'; -- #CINV-8151 ($373.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 373.66, `balance_due` = 0.00, `customerID` = 331 WHERE `mgptracker_id` = 4653 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 331, `erp_invoice_id` = 5971 WHERE `proc_trackerid` = 1653 AND `status` = 'Pending'; -- #CINV-5854 ($259.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 259.60, `balance_due` = 0.00, `customerID` = 331 WHERE `mgptracker_id` = 2418 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 215, `erp_invoice_id` = 4205 WHERE `proc_trackerid` = 3780 AND `status` = 'SENT'; -- #CINV-7673 ($44.81)
UPDATE `mgp_maintracker` SET `amount_paid` = 44.81, `balance_due` = 0.00, `customerID` = 215 WHERE `mgptracker_id` = 4186 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 511, `erp_invoice_id` = 5107 WHERE `proc_trackerid` = 2538 AND `status` = 'SENT'; -- #CINV-6740 ($154.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 154.36, `balance_due` = 0.00, `customerID` = 511 WHERE `mgptracker_id` = 3284 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 632, `erp_invoice_id` = 3000 WHERE `proc_trackerid` = 4874 AND `status` = 'SENT'; -- #CINV-8927 ($363.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 363.87, `balance_due` = 0.00, `customerID` = 632 WHERE `mgptracker_id` = 5394 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 632, `erp_invoice_id` = 3133 WHERE `proc_trackerid` = 4873 AND `status` = 'SENT'; -- #CINV-8790 ($789.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 789.16, `balance_due` = 0.00, `customerID` = 632 WHERE `mgptracker_id` = 5260 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 722, `erp_invoice_id` = 2770, `pharmacy_name` = 'MEDPLEX PHARMACY' WHERE `proc_trackerid` = 5167 AND `status` = 'SENT'; -- #CINV 9155 ($356.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 356.91, `balance_due` = 0.00, `customerID` = 722 WHERE `mgptracker_id` = 5623 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 722, `erp_invoice_id` = 3173, `pharmacy_name` = 'MEDPLEX PHARMACY' WHERE `proc_trackerid` = 4836 AND `status` = 'SENT'; -- #CINV-8750 ($217.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 217.74, `balance_due` = 0.00, `customerID` = 722 WHERE `mgptracker_id` = 5221 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 722, `erp_invoice_id` = 3228, `pharmacy_name` = 'MEDPLEX PHARMACY' WHERE `proc_trackerid` = 4835 AND `status` = 'SENT'; -- #CINV-8693 ($335.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 335.56, `balance_due` = 0.00, `customerID` = 722 WHERE `mgptracker_id` = 5166 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5032 WHERE `proc_trackerid` = 2649 AND `status` = 'SENT'; -- #CINV-6818 ($139.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 139.70, `balance_due` = 0.00 WHERE `mgptracker_id` = 3359 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5120 WHERE `proc_trackerid` = 2612 AND `status` = 'SENT'; -- #CINV-6726 ($137.81)
UPDATE `mgp_maintracker` SET `amount_paid` = 137.81, `balance_due` = 0.00 WHERE `mgptracker_id` = 3271 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5213 WHERE `proc_trackerid` = 2611 AND `status` = 'SENT'; -- #CINV-6631 ($137.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 137.46, `balance_due` = 0.00 WHERE `mgptracker_id` = 3178 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6602 WHERE `proc_trackerid` = 1000 AND `status` = 'Pending'; -- #CINV-5200 ($136.28)
UPDATE `mgp_maintracker` SET `amount_paid` = 136.28, `balance_due` = 0.00 WHERE `mgptracker_id` = 1785 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3975, `pharmacy_name` = 'MEDSCRIPTS PHARMACY' WHERE `proc_trackerid` = 3598 AND `status` = 'SENT'; -- #CINV-7907 ($200.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 200.45, `balance_due` = 0.00 WHERE `mgptracker_id` = 4417 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 394, `erp_invoice_id` = 4170 WHERE `proc_trackerid` = 3520 AND `status` = 'SENT'; -- #CINV-7708 ($141.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.00, `balance_due` = 0.00, `customerID` = 394 WHERE `mgptracker_id` = 4222 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 394, `erp_invoice_id` = 5402 WHERE `proc_trackerid` = 2283 AND `status` = 'SENT'; -- #CINV-6437 ($141.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.00, `balance_due` = 0.00, `customerID` = 394 WHERE `mgptracker_id` = 2988 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 394, `erp_invoice_id` = 6392 WHERE `proc_trackerid` = 1338 AND `status` = 'Pending'; -- #CINV-5413 ($141.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.00, `balance_due` = 0.00, `customerID` = 394 WHERE `mgptracker_id` = 1997 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 394, `erp_invoice_id` = 6573 WHERE `proc_trackerid` = 1032 AND `status` = 'Pending'; -- #CINV-5229 ($112.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.80, `balance_due` = 0.00, `customerID` = 394 WHERE `mgptracker_id` = 1816 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 589, `erp_invoice_id` = 5114 WHERE `proc_trackerid` = 2539 AND `status` = 'SENT'; -- #CINV-6732 ($130.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.25, `balance_due` = 0.00, `customerID` = 589 WHERE `mgptracker_id` = 3277 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 454, `erp_invoice_id` = 4375 WHERE `proc_trackerid` = 3980 AND `status` = 'SENT'; -- #CINV-7497 ($322.57)
UPDATE `mgp_maintracker` SET `amount_paid` = 322.57, `balance_due` = 0.00, `customerID` = 454 WHERE `mgptracker_id` = 4016 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4379, `pharmacy_name` = 'MIKES PHARMACY' WHERE `proc_trackerid` = 3492 AND `status` = 'Pending'; -- #CINV-7493 ($237.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 237.80, `balance_due` = 0.00 WHERE `mgptracker_id` = 4012 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 280, `erp_invoice_id` = 3937 WHERE `proc_trackerid` = 3973 AND `status` = 'SENT'; -- #CINV-7945 ($1063.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 1063.65, `balance_due` = 0.00, `customerID` = 280 WHERE `mgptracker_id` = 4455 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 705, `erp_invoice_id` = 4153 WHERE `proc_trackerid` = 3522 AND `status` = 'SENT'; -- #CINV-7726 ($110.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 110.18, `balance_due` = 0.00, `customerID` = 705 WHERE `mgptracker_id` = 4239 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 934, `erp_invoice_id` = 2615 WHERE `proc_trackerid` = 5106 AND `status` = 'SENT'; -- #CINV-9315 ($377.77)
UPDATE `mgp_maintracker` SET `amount_paid` = 377.77, `balance_due` = 0.00, `customerID` = 934 WHERE `mgptracker_id` = 5776 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4694 WHERE `proc_trackerid` = 3062 AND `status` = 'SENT'; -- #CINV-7171 ($149.93)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.93, `balance_due` = 0.00 WHERE `mgptracker_id` = 3697 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 535, `erp_invoice_id` = 4008, `pharmacy_name` = 'MONTGOMERY DRUGS CO' WHERE `proc_trackerid` = 3756 AND `status` = 'SENT'; -- #CINV-7874 ($150.29)
UPDATE `mgp_maintracker` SET `amount_paid` = 150.29, `balance_due` = 0.00, `customerID` = 535 WHERE `mgptracker_id` = 4384 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 535, `erp_invoice_id` = 5234, `pharmacy_name` = 'MONTGOMERY DRUGS CO' WHERE `proc_trackerid` = 2564 AND `status` = 'SENT'; -- #CINV-6610 ($188.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 188.90, `balance_due` = 0.00, `customerID` = 535 WHERE `mgptracker_id` = 3157 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 535, `erp_invoice_id` = 5520 WHERE `proc_trackerid` = 2240 AND `status` = 'Pending'; -- #CINV-6316 ($210.26)
UPDATE `mgp_maintracker` SET `amount_paid` = 210.26, `balance_due` = 0.00, `customerID` = 535 WHERE `mgptracker_id` = 2870 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 547, `erp_invoice_id` = 4467 WHERE `proc_trackerid` = 3272 AND `status` = 'SENT'; -- #CINV-7401 ($130.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.36, `balance_due` = 0.00, `customerID` = 547 WHERE `mgptracker_id` = 3924 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 547, `erp_invoice_id` = 4722 WHERE `proc_trackerid` = 3005 AND `status` = 'SENT'; -- #CINV-7139 ($173.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 173.25, `balance_due` = 0.00, `customerID` = 547 WHERE `mgptracker_id` = 3669 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 365, `erp_invoice_id` = 2676 WHERE `proc_trackerid` = 5125 AND `status` = 'SENT'; -- #CINV-9256 ($268.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.71, `balance_due` = 0.00, `customerID` = 365 WHERE `mgptracker_id` = 5717 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6079, `pharmacy_name` = 'MURPHY"S SAV - MOR PHARMACY' WHERE `proc_trackerid` = 2384 AND `status` = 'Pending'; -- #CINV-5740 ($279.41)
UPDATE `mgp_maintracker` SET `amount_paid` = 279.41, `balance_due` = 0.00 WHERE `mgptracker_id` = 2310 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = NULL, `erp_invoice_id` = 6404, `pharmacy_name` = 'MURPHY\'S SAV - MOR PHARMACY' WHERE `proc_trackerid` = 1163 AND `status` = 'WEBSITE'; -- #CINV-5400 ($284.29)
UPDATE `mgp_maintracker` SET `amount_paid` = 284.29, `balance_due` = 0.00 WHERE `mgptracker_id` = 1985 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6943, `pharmacy_name` = 'MURPHY\'S SAV - MOR PHARMACY' WHERE `proc_trackerid` = 592 AND `status` = 'Pending'; -- #CINV-4861 ($631.29)
UPDATE `mgp_maintracker` SET `amount_paid` = 631.29, `balance_due` = 0.00 WHERE `mgptracker_id` = 1446 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 348, `erp_invoice_id` = 6682, `pharmacy_name` = 'MURPHY\'S SAVE - MOR PHARMACY' WHERE `proc_trackerid` = 989 AND `status` = 'WEBSITE'; -- #CINV-5120 ($618.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 618.62, `balance_due` = 0.00, `customerID` = 348 WHERE `mgptracker_id` = 1705 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 493, `erp_invoice_id` = 3902 WHERE `proc_trackerid` = 4040 AND `status` = 'SENT'; -- #CINV-7980 ($347.54)
UPDATE `mgp_maintracker` SET `amount_paid` = 347.54, `balance_due` = 0.00, `customerID` = 493 WHERE `mgptracker_id` = 4490 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 493, `erp_invoice_id` = 4231 WHERE `proc_trackerid` = 3484 AND `status` = 'SENT'; -- #CINV-7647 ($144.96)
UPDATE `mgp_maintracker` SET `amount_paid` = 144.96, `balance_due` = 0.00, `customerID` = 493 WHERE `mgptracker_id` = 4160 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 493, `erp_invoice_id` = 4804 WHERE `proc_trackerid` = 2854 AND `status` = 'SENT'; -- #CINV-7056 ($304.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 304.64, `balance_due` = 0.00, `customerID` = 493 WHERE `mgptracker_id` = 3587 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 493, `erp_invoice_id` = 5146 WHERE `proc_trackerid` = 2571 AND `status` = 'SENT'; -- #CINV-6700 ($187.21)
UPDATE `mgp_maintracker` SET `amount_paid` = 187.21, `balance_due` = 0.00, `customerID` = 493 WHERE `mgptracker_id` = 3245 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 114, `erp_invoice_id` = 5531 WHERE `proc_trackerid` = 2284 AND `status` = 'SENT'; -- #CINV-6300 ($187.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 187.40, `balance_due` = 0.00, `customerID` = 114 WHERE `mgptracker_id` = 2859 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 793, `erp_invoice_id` = 2741 WHERE `proc_trackerid` = 5066 AND `status` = 'SENT'; -- #CINV-9209 ($353.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 353.80, `balance_due` = 0.00, `customerID` = 793 WHERE `mgptracker_id` = 5652 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 793, `erp_invoice_id` = 3090 WHERE `proc_trackerid` = 4774 AND `status` = 'SENT'; -- #CINV-8836 ($109.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 109.18, `balance_due` = 0.00, `customerID` = 793 WHERE `mgptracker_id` = 5304 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 591, `erp_invoice_id` = 3941 WHERE `proc_trackerid` = 4189 AND `status` = 'SENT'; -- #CINV-7941 ($154.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 154.44, `balance_due` = 0.00, `customerID` = 591 WHERE `mgptracker_id` = 4451 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 850, `erp_invoice_id` = 2695 WHERE `proc_trackerid` = 5080 AND `status` = 'SENT'; -- #CINV-9237 ($345.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 345.36, `balance_due` = 0.00, `customerID` = 850 WHERE `mgptracker_id` = 5698 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 941, `erp_invoice_id` = 3985 WHERE `proc_trackerid` = 3921 AND `status` = 'SENT'; -- #CINV-7897 ($184.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 184.35, `balance_due` = 0.00, `customerID` = 941 WHERE `mgptracker_id` = 4407 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 941, `erp_invoice_id` = 4672 WHERE `proc_trackerid` = 3235 AND `status` = 'SENT'; -- #CINV-7193 ($295.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 295.35, `balance_due` = 0.00, `customerID` = 941 WHERE `mgptracker_id` = 3719 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 941, `erp_invoice_id` = 6124 WHERE `proc_trackerid` = 1693 AND `status` = 'Pending'; -- #CINV-5695 ($392.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 392.00, `balance_due` = 0.00, `customerID` = 941 WHERE `mgptracker_id` = 2265 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 358, `erp_invoice_id` = 4653 WHERE `proc_trackerid` = 3196 AND `status` = 'SENT'; -- #CINV-7212 ($131.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 131.00, `balance_due` = 0.00, `customerID` = 358 WHERE `mgptracker_id` = 3738 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 366, `erp_invoice_id` = 5309 WHERE `proc_trackerid` = 2540 AND `status` = 'SENT'; -- #CINV-6532 ($141.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 141.55, `balance_due` = 0.00, `customerID` = 366 WHERE `mgptracker_id` = 3081 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3900 WHERE `proc_trackerid` = 3908 AND `status` = 'SENT'; -- #CINV-7982 ($563.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 563.85, `balance_due` = 0.00 WHERE `mgptracker_id` = 4492 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5326 WHERE `proc_trackerid` = 2514 AND `status` = 'SENT'; -- #CINV-6514 ($323.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 323.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 3064 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 88, `erp_invoice_id` = 6885 WHERE `proc_trackerid` = 648 AND `status` = 'Pending'; -- #CINV-4919 ($344.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 344.12, `balance_due` = 0.00, `customerID` = 88 WHERE `mgptracker_id` = 1504 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 2737 WHERE `proc_trackerid` = 5068 AND `status` = 'SENT'; -- #CINV-9188 ($161.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 161.64, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 5656 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 2777 WHERE `proc_trackerid` = 5067 AND `status` = 'SENT'; -- #CINV-9149 ($242.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 242.66, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 5616 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 3963 WHERE `proc_trackerid` = 3782 AND `status` = 'SENT'; -- #CINV-7919 ($516.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 516.90, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 4429 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 5963 WHERE `proc_trackerid` = 1708 AND `status` = 'Pending'; -- #CINV-5862 ($204.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 204.90, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 2427 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 6178 WHERE `proc_trackerid` = 1434 AND `status` = 'Pending'; -- #CINV-5641 ($143.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 143.86, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 2211 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 6213 WHERE `proc_trackerid` = 1435 AND `status` = 'Pending'; -- #CINV-5606 ($680.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 680.40, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 2176 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 185, `erp_invoice_id` = 6431 WHERE `proc_trackerid` = 1140 AND `status` = 'Pending'; -- #CINV-5373 ($927.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 927.88, `balance_due` = 0.00, `customerID` = 185 WHERE `mgptracker_id` = 1958 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2712 WHERE `proc_trackerid` = 5081 AND `status` = 'SENT'; -- #CINV-9215 ($1012.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 1012.38, `balance_due` = 0.00, `customerID` = 847 WHERE `mgptracker_id` = 5681 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2765 WHERE `proc_trackerid` = 5082 AND `status` = 'SENT'; -- #CINV-9158 ($105.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 105.32, `balance_due` = 0.00 WHERE `mgptracker_id` = 5628 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 214, `erp_invoice_id` = 2604 WHERE `proc_trackerid` = 5128 AND `status` = 'SENT'; -- CINV-9301 ($435.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.35, `balance_due` = 0.00, `customerID` = 214 WHERE `mgptracker_id` = 5903 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2793, `pharmacy_name` = 'PARKERS PHARMACY' WHERE `proc_trackerid` = 5070 AND `status` = 'SENT'; -- #CINV-9133 ($432.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 432.86, `balance_due` = 0.00 WHERE `mgptracker_id` = 5600 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2837, `pharmacy_name` = 'PARKERS PHARMACY' WHERE `proc_trackerid` = 5069 AND `status` = 'SENT'; -- #CINV-9093 ($435.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.35, `balance_due` = 0.00 WHERE `mgptracker_id` = 5557 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2997, `pharmacy_name` = 'PARKERS PHARMACY' WHERE `proc_trackerid` = 4709 AND `status` = 'SENT'; -- #CINV-8930 ($429.26)
UPDATE `mgp_maintracker` SET `amount_paid` = 429.26, `balance_due` = 0.00 WHERE `mgptracker_id` = 5397 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4367, `pharmacy_name` = 'PARKERS PHARMACY' WHERE `proc_trackerid` = 3433 AND `status` = 'SENT'; -- #CINV-7505 ($127.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 127.60, `balance_due` = 0.00 WHERE `mgptracker_id` = 4024 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4393, `pharmacy_name` = 'PARKERS PHARMACY' WHERE `proc_trackerid` = 3432 AND `status` = 'SENT'; -- #CINV-7478 ($128.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 128.65, `balance_due` = 0.00 WHERE `mgptracker_id` = 3998 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6922 WHERE `proc_trackerid` = 634 AND `status` = 'Pending'; -- #CINV-4882 ($389.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 389.40, `balance_due` = 0.00 WHERE `mgptracker_id` = 1467 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 944, `erp_invoice_id` = 2901 WHERE `proc_trackerid` = 5071 AND `status` = 'SENT'; -- #CINV-9028 ($371.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 371.27, `balance_due` = 0.00, `customerID` = 944 WHERE `mgptracker_id` = 5494 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 318, `erp_invoice_id` = 2661, `pharmacy_name` = 'PARSIPPANY PHARMACY' WHERE `proc_trackerid` = 5093 AND `status` = 'SENT'; -- #CINV-9271 ($169.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.27, `balance_due` = 0.00, `customerID` = 318 WHERE `mgptracker_id` = 5732 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2771, `pharmacy_name` = 'PARVINS PHARMACY' WHERE `proc_trackerid` = 4965 AND `status` = 'SENT'; -- #CINV-9189 ($372.17)
UPDATE `mgp_maintracker` SET `amount_paid` = 372.17, `balance_due` = 0.00 WHERE `mgptracker_id` = 5622 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 635, `erp_invoice_id` = 3087 WHERE `proc_trackerid` = 4851 AND `status` = 'SENT'; -- #CINV-8839 ($397.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 397.90, `balance_due` = 0.00, `customerID` = 635 WHERE `mgptracker_id` = 5307 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 635, `erp_invoice_id` = 3881 WHERE `proc_trackerid` = 3893 AND `status` = 'SENT'; -- #CINV-8003 ($164.48)
UPDATE `mgp_maintracker` SET `amount_paid` = 164.48, `balance_due` = 0.00, `customerID` = 635 WHERE `mgptracker_id` = 4511 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 635, `erp_invoice_id` = 4466 WHERE `proc_trackerid` = 3370 AND `status` = 'SENT'; -- #CINV-7402 ($95.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 95.25, `balance_due` = 0.00, `customerID` = 635 WHERE `mgptracker_id` = 3925 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 635, `erp_invoice_id` = 4480 WHERE `proc_trackerid` = 3369 AND `status` = 'SENT'; -- #CINV-7386 ($230.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 230.40, `balance_due` = 0.00, `customerID` = 635 WHERE `mgptracker_id` = 3911 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 635, `erp_invoice_id` = 4616 WHERE `proc_trackerid` = 3270 AND `status` = 'SENT'; -- #CINV-7249 ($149.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.00, `balance_due` = 0.00, `customerID` = 635 WHERE `mgptracker_id` = 3775 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 526, `erp_invoice_id` = 5602 WHERE `proc_trackerid` = 2241 AND `status` = 'Pending'; -- #CINV-6230 ($272.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 272.90, `balance_due` = 0.00, `customerID` = 526 WHERE `mgptracker_id` = 2788 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 550, `erp_invoice_id` = 3062 WHERE `proc_trackerid` = 4711 AND `status` = 'SENT'; -- #CINV-8865 ($198.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 198.83, `balance_due` = 0.00, `customerID` = 550 WHERE `mgptracker_id` = 5332 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 550, `erp_invoice_id` = 5265 WHERE `proc_trackerid` = 2541 AND `status` = 'SENT'; -- #CINV-6577 ($222.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 222.85, `balance_due` = 0.00, `customerID` = 550 WHERE `mgptracker_id` = 3125 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 104, `erp_invoice_id` = 5882 WHERE `proc_trackerid` = 1723 AND `status` = 'Pending'; -- #CINV-5943 ($366.72)
UPDATE `mgp_maintracker` SET `amount_paid` = 366.72, `balance_due` = 0.00, `customerID` = 104 WHERE `mgptracker_id` = 2508 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 330, `erp_invoice_id` = 4016 WHERE `proc_trackerid` = 4041 AND `status` = 'SENT'; -- #CINV-7866 ($212.31)
UPDATE `mgp_maintracker` SET `amount_paid` = 212.31, `balance_due` = 0.00, `customerID` = 330 WHERE `mgptracker_id` = 4376 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 330, `erp_invoice_id` = 5200 WHERE `proc_trackerid` = 2650 AND `status` = 'SENT'; -- #CINV-6644 ($185.22)
UPDATE `mgp_maintracker` SET `amount_paid` = 185.22, `balance_due` = 0.00, `customerID` = 330 WHERE `mgptracker_id` = 3191 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 274, `erp_invoice_id` = 5336 WHERE `proc_trackerid` = 2565 AND `status` = 'SENT'; -- #CINV-6505 ($391.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 391.65, `balance_due` = 0.00, `customerID` = 274 WHERE `mgptracker_id` = 3054 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 419, `erp_invoice_id` = 3875 WHERE `proc_trackerid` = 3909 AND `status` = 'SENT'; -- #CINV-8010 ($225.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 225.27, `balance_due` = 0.00, `customerID` = 419 WHERE `mgptracker_id` = 4517 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 141, `erp_invoice_id` = 6969 WHERE `proc_trackerid` = 722 AND `status` = 'Pending'; -- #CINV-4835 ($230.61)
UPDATE `mgp_maintracker` SET `amount_paid` = 230.61, `balance_due` = 0.00, `customerID` = 141 WHERE `mgptracker_id` = 1420 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 325, `erp_invoice_id` = 6693 WHERE `proc_trackerid` = 979 AND `status` = 'Pending'; -- #CINV-5109 ($117.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 117.60, `balance_due` = 0.00, `customerID` = 325 WHERE `mgptracker_id` = 1694 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 949, `erp_invoice_id` = 6028 WHERE `proc_trackerid` = 1695 AND `status` = 'Pending'; -- #CINV-5790 ($129.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.20, `balance_due` = 0.00, `customerID` = 949 WHERE `mgptracker_id` = 2361 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 415, `erp_invoice_id` = 3012 WHERE `proc_trackerid` = 4713 AND `status` = 'SENT'; -- #CINV-8918 ($487.54)
UPDATE `mgp_maintracker` SET `amount_paid` = 487.54, `balance_due` = 0.00, `customerID` = 415 WHERE `mgptracker_id` = 5382 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 459, `erp_invoice_id` = 6041 WHERE `proc_trackerid` = 1696 AND `status` = 'Pending'; -- #CINV-5778 ($135.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 135.50, `balance_due` = 0.00, `customerID` = 459 WHERE `mgptracker_id` = 2348 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 543, `erp_invoice_id` = 5016 WHERE `proc_trackerid` = 2651 AND `status` = 'SENT'; -- #CINV-6833 ($263.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 263.75, `balance_due` = 0.00, `customerID` = 543 WHERE `mgptracker_id` = 3375 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 548, `erp_invoice_id` = 4731 WHERE `proc_trackerid` = 3138 AND `status` = 'SENT'; -- #CINV-7130 ($589.13)
UPDATE `mgp_maintracker` SET `amount_paid` = 589.13, `balance_due` = 0.00, `customerID` = 548 WHERE `mgptracker_id` = 3660 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 548, `erp_invoice_id` = 5410 WHERE `proc_trackerid` = 2504 AND `status` = 'SENT'; -- #CINV-6429 ($1093.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 1093.36, `balance_due` = 0.00, `customerID` = 548 WHERE `mgptracker_id` = 2980 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 741, `erp_invoice_id` = 3138 WHERE `proc_trackerid` = 4714 AND `status` = 'SENT'; -- #CINV-8785 ($153.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 153.56, `balance_due` = 0.00, `customerID` = 741 WHERE `mgptracker_id` = 5255 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 125, `erp_invoice_id` = 2999 WHERE `proc_trackerid` = 4715 AND `status` = 'SENT'; -- #CINV-8928 ($268.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.16, `balance_due` = 0.00, `customerID` = 125 WHERE `mgptracker_id` = 5395 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 125, `erp_invoice_id` = 5902 WHERE `proc_trackerid` = 1698 AND `status` = 'Pending'; -- #CINV-5923 ($149.92)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.92, `balance_due` = 0.00, `customerID` = 125 WHERE `mgptracker_id` = 2488 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 125, `erp_invoice_id` = 5997 WHERE `proc_trackerid` = 1697 AND `status` = 'Pending'; -- #CINV-5825 ($155.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 155.60, `balance_due` = 0.00, `customerID` = 125 WHERE `mgptracker_id` = 2392 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 90, `erp_invoice_id` = 2882 WHERE `proc_trackerid` = 5094 AND `status` = 'SENT'; -- CINV-9020 ($366.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 366.47, `balance_due` = 0.00, `customerID` = 90 WHERE `mgptracker_id` = 6367 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 90, `erp_invoice_id` = 5569 WHERE `proc_trackerid` = 2168 AND `status` = 'SENT'; -- #CINV-6263 ($210.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 210.15, `balance_due` = 0.00, `customerID` = 90 WHERE `mgptracker_id` = 2821 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 102, `erp_invoice_id` = 3073 WHERE `proc_trackerid` = 5083 AND `status` = 'SENT'; -- #CINV-8854 ($400.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 400.42, `balance_due` = 0.00, `customerID` = 102 WHERE `mgptracker_id` = 5321 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 565, `erp_invoice_id` = 2964 WHERE `proc_trackerid` = 5095 AND `status` = 'SENT'; -- #CINV-8962 ($380.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 380.62, `balance_due` = 0.00, `customerID` = 565 WHERE `mgptracker_id` = 5430 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 539, `erp_invoice_id` = 3165 WHERE `proc_trackerid` = 4716 AND `status` = 'SENT'; -- #CINV-8759 ($187.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 187.10, `balance_due` = 0.00, `customerID` = 539 WHERE `mgptracker_id` = 5229 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 581, `erp_invoice_id` = 5165 WHERE `proc_trackerid` = 2515 AND `status` = 'SENT'; -- #CINV-6681 ($104.58)
UPDATE `mgp_maintracker` SET `amount_paid` = 104.58, `balance_due` = 0.00, `customerID` = 581 WHERE `mgptracker_id` = 3226 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 417, `erp_invoice_id` = 5168 WHERE `proc_trackerid` = 2524 AND `status` = 'SENT'; -- #CINV-6677 ($361.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 361.15, `balance_due` = 0.00, `customerID` = 417 WHERE `mgptracker_id` = 3223 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5196 WHERE `proc_trackerid` = 2652 AND `status` = 'SENT'; -- #CINV-6648 ($295.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 295.88, `balance_due` = 0.00 WHERE `mgptracker_id` = 3195 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6155 WHERE `proc_trackerid` = 1725 AND `status` = 'Pending'; -- #CINV-5664 ($266.67)
UPDATE `mgp_maintracker` SET `amount_paid` = 266.67, `balance_due` = 0.00 WHERE `mgptracker_id` = 2234 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6642 WHERE `proc_trackerid` = 1002 AND `status` = 'Pending'; -- #CINV-5160 ($339.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 339.40, `balance_due` = 0.00 WHERE `mgptracker_id` = 1745 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6827 WHERE `proc_trackerid` = 1001 AND `status` = 'Pending'; -- #CINV-4976 ($186.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 1562 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6958, `pharmacy_name` = 'PREMIER HOME PHARMACY' WHERE `proc_trackerid` = 684 AND `status` = 'Pending'; -- #CINV-4846 ($182.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 182.76, `balance_due` = 0.00 WHERE `mgptracker_id` = 1431 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 202, `erp_invoice_id` = 4110 WHERE `proc_trackerid` = 3894 AND `status` = 'SENT'; -- #CINV-7771 ($274.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 274.20, `balance_due` = 0.00, `customerID` = 202 WHERE `mgptracker_id` = 4282 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2878 WHERE `proc_trackerid` = 5054 AND `status` = 'SENT'; -- #CINV-9049 ($127.02)
UPDATE `mgp_maintracker` SET `amount_paid` = 127.02, `balance_due` = 0.00 WHERE `mgptracker_id` = 5516 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3286 WHERE `proc_trackerid` = 5053 AND `status` = 'SENT'; -- #CINV-8632 ($368.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 368.35, `balance_due` = 0.00 WHERE `mgptracker_id` = 5108 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 220, `erp_invoice_id` = 4363 WHERE `proc_trackerid` = 3493 AND `status` = 'SENT'; -- #CINV-7510 ($134.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 134.95, `balance_due` = 0.00, `customerID` = 220 WHERE `mgptracker_id` = 4028 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 562, `erp_invoice_id` = 3225 WHERE `proc_trackerid` = 4717 AND `status` = 'SENT'; -- #CINV-8696 ($559.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 559.69, `balance_due` = 0.00, `customerID` = 562 WHERE `mgptracker_id` = 5169 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 77, `erp_invoice_id` = 3994 WHERE `proc_trackerid` = 3910 AND `status` = 'SENT'; -- #CINV-7888 ($2144.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 2144.50, `balance_due` = 0.00, `customerID` = 77 WHERE `mgptracker_id` = 4398 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 268, `erp_invoice_id` = 5272 WHERE `proc_trackerid` = 2543 AND `status` = 'SENT'; -- #CINV-6569 ($117.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 117.10, `balance_due` = 0.00, `customerID` = 268 WHERE `mgptracker_id` = 3118 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 268, `erp_invoice_id` = 6764 WHERE `proc_trackerid` = 1339 AND `status` = 'Pending'; -- #CINV-5041 ($124.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 124.45, `balance_due` = 0.00, `customerID` = 268 WHERE `mgptracker_id` = 1625 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 484, `erp_invoice_id` = 3883 WHERE `proc_trackerid` = 4021 AND `status` = 'SENT'; -- #CINV-8001 ($485.68)
UPDATE `mgp_maintracker` SET `amount_paid` = 485.68, `balance_due` = 0.00, `customerID` = 484 WHERE `mgptracker_id` = 4509 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 484, `erp_invoice_id` = 5085 WHERE `proc_trackerid` = 2781 AND `status` = 'SENT'; -- #CINV-6764 ($143.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 143.75, `balance_due` = 0.00, `customerID` = 484 WHERE `mgptracker_id` = 3306 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 484, `erp_invoice_id` = 5055 WHERE `proc_trackerid` = 2544 AND `status` = 'SENT'; -- #CINV-6595 ($412.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 412.60, `balance_due` = 0.00, `customerID` = 484 WHERE `mgptracker_id` = 3142 AND `credit_applied` = 0.00;
UPDATE `erp_invoices` SET `customer_id` = 484 WHERE `erp_invoice_id` = 5055 AND `customer_id` = 0;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 733, `erp_invoice_id` = 3814 WHERE `proc_trackerid` = 3886 AND `status` = 'SENT'; -- #CINV-8072 ($462.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 462.36, `balance_due` = 0.00, `customerID` = 733 WHERE `mgptracker_id` = 4578 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 293, `erp_invoice_id` = 3336 WHERE `proc_trackerid` = 4727 AND `status` = 'SENT'; -- #CINV-8585 ($425.63)
UPDATE `mgp_maintracker` SET `amount_paid` = 425.63, `balance_due` = 0.00, `customerID` = 293 WHERE `mgptracker_id` = 5058 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 700, `erp_invoice_id` = 3266 WHERE `proc_trackerid` = 4718 AND `status` = 'SENT'; -- #CINV-8656 ($213.26)
UPDATE `mgp_maintracker` SET `amount_paid` = 213.26, `balance_due` = 0.00, `customerID` = 700 WHERE `mgptracker_id` = 5128 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 34, `erp_invoice_id` = 6660 WHERE `proc_trackerid` = 1003 AND `status` = 'Pending'; -- #CINV-5141 ($704.24)
UPDATE `mgp_maintracker` SET `amount_paid` = 704.24, `balance_due` = 0.00, `customerID` = 34 WHERE `mgptracker_id` = 1727 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 291, `erp_invoice_id` = 3250 WHERE `proc_trackerid` = 4595 AND `status` = 'SENT'; -- #CINV-8672 ($149.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.38, `balance_due` = 0.00, `customerID` = 291 WHERE `mgptracker_id` = 5144 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 810, `erp_invoice_id` = 2782, `pharmacy_name` = 'RELIABLE PHARMACY' WHERE `proc_trackerid` = 5046 AND `status` = 'Pending'; -- #CINV-9163 ($142.14)
UPDATE `mgp_maintracker` SET `amount_paid` = 142.14, `balance_due` = 0.00, `customerID` = 810 WHERE `mgptracker_id` = 5611 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 810, `erp_invoice_id` = 3034, `pharmacy_name` = 'RELIABLE PHARMACY' WHERE `proc_trackerid` = 5045 AND `status` = 'Pending'; -- #CINV-8885 ($125.68)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.68, `balance_due` = 0.00, `customerID` = 810 WHERE `mgptracker_id` = 5360 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 244, `erp_invoice_id` = 3007 WHERE `proc_trackerid` = 4738 AND `status` = 'SENT'; -- #CINV-8920 ($425.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 425.62, `balance_due` = 0.00, `customerID` = 244 WHERE `mgptracker_id` = 5387 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 164, `erp_invoice_id` = 3766 WHERE `proc_trackerid` = 3823 AND `status` = 'SENT'; -- #CINV-8124 ($287.14)
UPDATE `mgp_maintracker` SET `amount_paid` = 287.14, `balance_due` = 0.00, `customerID` = 164 WHERE `mgptracker_id` = 4627 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 164, `erp_invoice_id` = 3859 WHERE `proc_trackerid` = 3895 AND `status` = 'SENT'; -- #CINV-8027 ($133.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 133.16, `balance_due` = 0.00, `customerID` = 164 WHERE `mgptracker_id` = 4533 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 479, `erp_invoice_id` = 3433 WHERE `proc_trackerid` = 4719 AND `status` = 'SENT'; -- #CINV-8477 ($195.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.49, `balance_due` = 0.00, `customerID` = 479 WHERE `mgptracker_id` = 4960 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 479, `erp_invoice_id` = 3959 WHERE `proc_trackerid` = 4042 AND `status` = 'SENT'; -- #CINV-7923 ($268.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 268.15, `balance_due` = 0.00, `customerID` = 479 WHERE `mgptracker_id` = 4433 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 697, `erp_invoice_id` = 2727 WHERE `proc_trackerid` = 4966 AND `status` = 'SENT'; -- #CINV-9212 ($513.30)
UPDATE `mgp_maintracker` SET `amount_paid` = 513.30, `balance_due` = 0.00, `customerID` = 697 WHERE `mgptracker_id` = 5666 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 620, `erp_invoice_id` = 4221 WHERE `proc_trackerid` = 3677 AND `status` = 'SENT'; -- #CINV-7657 ($380.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 380.95, `balance_due` = 0.00, `customerID` = 620 WHERE `mgptracker_id` = 4170 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 620, `erp_invoice_id` = 4365 WHERE `proc_trackerid` = 3412 AND `status` = 'SENT'; -- #CINV-7507 ($105.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 105.60, `balance_due` = 0.00, `customerID` = 620 WHERE `mgptracker_id` = 4026 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 620, `erp_invoice_id` = 4473 WHERE `proc_trackerid` = 3411 AND `status` = 'SENT'; -- #CINV-7393 ($143.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 143.80, `balance_due` = 0.00, `customerID` = 620 WHERE `mgptracker_id` = 3918 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 693, `erp_invoice_id` = 3094 WHERE `proc_trackerid` = 4810 AND `status` = 'SENT'; -- #CINV-8831 ($535.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 535.47, `balance_due` = 0.00, `customerID` = 693 WHERE `mgptracker_id` = 5300 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 959, `erp_invoice_id` = 4360, `pharmacy_name` = 'ROCKYS MED SHOPPE' WHERE `proc_trackerid` = 3406 AND `status` = 'SENT'; -- #CINV-7513 ($174.08)
UPDATE `mgp_maintracker` SET `amount_paid` = 174.08, `balance_due` = 0.00, `customerID` = 959 WHERE `mgptracker_id` = 4031 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 633, `erp_invoice_id` = 2885 WHERE `proc_trackerid` = 5168 AND `status` = 'SENT'; -- #CINV-9043 ($115.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 115.45, `balance_due` = 0.00, `customerID` = 633 WHERE `mgptracker_id` = 5510 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 530, `erp_invoice_id` = 5260 WHERE `proc_trackerid` = 2567 AND `status` = 'SENT'; -- #CINV-6580 ($206.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 206.10, `balance_due` = 0.00, `customerID` = 530 WHERE `mgptracker_id` = 3130 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 452, `erp_invoice_id` = 4029 WHERE `proc_trackerid` = 3757 AND `status` = 'SENT'; -- #CINV-7853 ($794.37)
UPDATE `mgp_maintracker` SET `amount_paid` = 794.37, `balance_due` = 0.00, `customerID` = 452 WHERE `mgptracker_id` = 4363 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4278 WHERE `proc_trackerid` = 3407 AND `status` = 'SENT'; -- #CINV-7597 ($134.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 134.35, `balance_due` = 0.00 WHERE `mgptracker_id` = 4113 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 197, `erp_invoice_id` = 2703 WHERE `proc_trackerid` = 5057 AND `status` = 'SENT'; -- #CINV-9228 ($396.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 396.65, `balance_due` = 0.00, `customerID` = 197 WHERE `mgptracker_id` = 5690 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 197, `erp_invoice_id` = 3235 WHERE `proc_trackerid` = 4757 AND `status` = 'SENT'; -- #CINV-8687 ($329.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 329.16, `balance_due` = 0.00, `customerID` = 197 WHERE `mgptracker_id` = 5159 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3829 WHERE `proc_trackerid` = 3799 AND `status` = 'SENT'; -- #CINV-8057 ($444.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 444.32, `balance_due` = 0.00 WHERE `mgptracker_id` = 4563 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 250, `erp_invoice_id` = 2846 WHERE `proc_trackerid` = 5108 AND `status` = 'SENT'; -- #CINV-9085 ($366.96)
UPDATE `mgp_maintracker` SET `amount_paid` = 366.96, `balance_due` = 0.00, `customerID` = 250 WHERE `mgptracker_id` = 5548 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 531, `erp_invoice_id` = 2889 WHERE `proc_trackerid` = 5097 AND `status` = 'SENT'; -- #CINV-9040 ($422.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 422.16, `balance_due` = 0.00, `customerID` = 531 WHERE `mgptracker_id` = 5506 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 531, `erp_invoice_id` = 4342 WHERE `proc_trackerid` = 3534 AND `status` = 'SENT'; -- #CINV-7532 ($272.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 272.90, `balance_due` = 0.00, `customerID` = 531 WHERE `mgptracker_id` = 4049 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5055, `pharmacy_name` = 'S&W PHARMACY' WHERE `proc_trackerid` = 2799 AND `status` = 'SENT'; -- #CINV-6595 ($600.08)
UPDATE `mgp_maintracker` SET `amount_paid` = 600.08, `balance_due` = 0.00 WHERE `mgptracker_id` = 3336 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 469, `erp_invoice_id` = 2697 WHERE `proc_trackerid` = 5143 AND `status` = 'SENT'; -- #CINV-9242 ($446.07)
UPDATE `mgp_maintracker` SET `amount_paid` = 446.07, `balance_due` = 0.00, `customerID` = 469 WHERE `mgptracker_id` = 5696 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 469, `erp_invoice_id` = 5994 WHERE `proc_trackerid` = 1726 AND `status` = 'Pending'; -- #CINV-5830 ($1508.62)
UPDATE `mgp_maintracker` SET `amount_paid` = 1508.62, `balance_due` = 0.00, `customerID` = 469 WHERE `mgptracker_id` = 2395 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 497, `erp_invoice_id` = 5769 WHERE `proc_trackerid` = 2568 AND `status` = 'SENT'; -- #CINV-6059 ($129.25)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.25, `balance_due` = 0.00, `customerID` = 497 WHERE `mgptracker_id` = 2621 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 389, `erp_invoice_id` = 3037 WHERE `proc_trackerid` = 4720 AND `status` = 'SENT'; -- #CINV-8891 ($448.72)
UPDATE `mgp_maintracker` SET `amount_paid` = 448.72, `balance_due` = 0.00, `customerID` = 389 WHERE `mgptracker_id` = 5357 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 389, `erp_invoice_id` = 3920 WHERE `proc_trackerid` = 4043 AND `status` = 'SENT'; -- #CINV-7962 ($205.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.38, `balance_due` = 0.00, `customerID` = 389 WHERE `mgptracker_id` = 4472 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 389, `erp_invoice_id` = 5267 WHERE `proc_trackerid` = 2546 AND `status` = 'SENT'; -- #CINV-6575 ($242.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 242.56, `balance_due` = 0.00, `customerID` = 389 WHERE `mgptracker_id` = 3123 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 389, `erp_invoice_id` = 6039 WHERE `proc_trackerid` = 1699 AND `status` = 'Pending'; -- #CINV-5780 ($247.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 247.49, `balance_due` = 0.00, `customerID` = 389 WHERE `mgptracker_id` = 2350 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 241, `erp_invoice_id` = 3150 WHERE `proc_trackerid` = 4722 AND `status` = 'SENT'; -- #CINV-8773 ($370.02)
UPDATE `mgp_maintracker` SET `amount_paid` = 370.02, `balance_due` = 0.00, `customerID` = 241 WHERE `mgptracker_id` = 5244 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 241, `erp_invoice_id` = 3813 WHERE `proc_trackerid` = 4044 AND `status` = 'SENT'; -- #CINV-8075 ($396.03)
UPDATE `mgp_maintracker` SET `amount_paid` = 396.03, `balance_due` = 0.00, `customerID` = 241 WHERE `mgptracker_id` = 4579 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 241, `erp_invoice_id` = 5186 WHERE `proc_trackerid` = 2516 AND `status` = 'SENT'; -- #CINV-6658 ($129.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 129.80, `balance_due` = 0.00, `customerID` = 241 WHERE `mgptracker_id` = 3205 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 241, `erp_invoice_id` = 6927, `pharmacy_name` = 'SALDO DRUGS' WHERE `proc_trackerid` = 621 AND `status` = 'Pending'; -- #CINV-4877 ($127.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 127.74, `balance_due` = 0.00, `customerID` = 241 WHERE `mgptracker_id` = 1462 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 338, `erp_invoice_id` = 3019, `pharmacy_name` = 'SALEM DRUG' WHERE `proc_trackerid` = 4721 AND `status` = 'SENT'; -- #CINV-8906 ($361.54)
UPDATE `mgp_maintracker` SET `amount_paid` = 361.54, `balance_due` = 0.00, `customerID` = 338 WHERE `mgptracker_id` = 5375 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6068 WHERE `proc_trackerid` = 1700 AND `status` = 'Pending'; -- #CINV-5751 ($191.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 191.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 2321 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 602, `erp_invoice_id` = 2776 WHERE `proc_trackerid` = 5169 AND `status` = 'SENT'; -- #CINV-9150 ($288.53)
UPDATE `mgp_maintracker` SET `amount_paid` = 288.53, `balance_due` = 0.00, `customerID` = 602 WHERE `mgptracker_id` = 5617 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 495, `erp_invoice_id` = 3979 WHERE `proc_trackerid` = 3974 AND `status` = 'SENT'; -- #CINV-7903 ($277.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 277.15, `balance_due` = 0.00, `customerID` = 495 WHERE `mgptracker_id` = 4413 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 487, `erp_invoice_id` = 3523 WHERE `proc_trackerid` = 4466 AND `status` = 'SENT'; -- #CINV-8385 ($223.51)
UPDATE `mgp_maintracker` SET `amount_paid` = 223.51, `balance_due` = 0.00, `customerID` = 487 WHERE `mgptracker_id` = 4870 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 446, `erp_invoice_id` = 5576 WHERE `proc_trackerid` = 2497 AND `status` = 'SENT'; -- #CINV-6256 ($300.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 300.15, `balance_due` = 0.00, `customerID` = 446 WHERE `mgptracker_id` = 2814 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 275, `erp_invoice_id` = 6668 WHERE `proc_trackerid` = 985 AND `status` = 'Pending'; -- #CINV-5134 ($171.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 171.05, `balance_due` = 0.00, `customerID` = 275 WHERE `mgptracker_id` = 1719 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 968, `erp_invoice_id` = 5318 WHERE `proc_trackerid` = 2547 AND `status` = 'SENT'; -- #CINV-6523 ($161.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 161.05, `balance_due` = 0.00, `customerID` = 968 WHERE `mgptracker_id` = 3072 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 968, `erp_invoice_id` = 6703 WHERE `proc_trackerid` = 1004 AND `status` = 'Pending'; -- #CINV-5099 ($207.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 207.55, `balance_due` = 0.00, `customerID` = 968 WHERE `mgptracker_id` = 1684 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 60, `erp_invoice_id` = 2636 WHERE `proc_trackerid` = 5131 AND `status` = 'SENT'; -- #CINV-9297 ($261.48)
UPDATE `mgp_maintracker` SET `amount_paid` = 261.48, `balance_due` = 0.00, `customerID` = 60 WHERE `mgptracker_id` = 5757 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 60, `erp_invoice_id` = 5915 WHERE `proc_trackerid` = 1728 AND `status` = 'Pending'; -- #CINV-5910 ($295.98)
UPDATE `mgp_maintracker` SET `amount_paid` = 295.98, `balance_due` = 0.00, `customerID` = 60 WHERE `mgptracker_id` = 2475 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2883 WHERE `proc_trackerid` = 5109 AND `status` = 'SENT'; -- #CINV-9045 ($401.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 401.00, `balance_due` = 0.00, `customerID` = 706 WHERE `mgptracker_id` = 5512 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 2679 WHERE `proc_trackerid` = 5059 AND `status` = 'SENT'; -- #CINV-9254 ($551.82)
UPDATE `mgp_maintracker` SET `amount_paid` = 551.82, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 5714 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 4701 WHERE `proc_trackerid` = 2890 AND `status` = 'SENT'; -- #CINV-7164 ($435.69)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.69, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 3690 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 4870 WHERE `proc_trackerid` = 2722 AND `status` = 'Pending'; -- #CINV-6985 ($422.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 422.04, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 3521 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 5140 WHERE `proc_trackerid` = 2498 AND `status` = 'SENT'; -- #CINV-6708 ($417.88)
UPDATE `mgp_maintracker` SET `amount_paid` = 417.88, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 3251 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 5331 WHERE `proc_trackerid` = 2243 AND `status` = 'Pending'; -- #CINV-6510 ($422.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 422.44, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 3059 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6202 WHERE `proc_trackerid` = 1397 AND `status` = 'WEBSITE'; -- #CINV-5617 ($437.57)
UPDATE `mgp_maintracker` SET `amount_paid` = 437.57, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 2187 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6328 WHERE `proc_trackerid` = 1269 AND `status` = 'WEBSITE'; -- #CINV-5481 ($421.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 421.83, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 2061 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6420 WHERE `proc_trackerid` = 1146 AND `status` = 'WEBSITE'; -- #CINV-5384 ($418.64)
UPDATE `mgp_maintracker` SET `amount_paid` = 418.64, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 1969 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 6559 WHERE `proc_trackerid` = 974 AND `status` = 'Pending'; -- #CINV-5245 ($435.21)
UPDATE `mgp_maintracker` SET `amount_paid` = 435.21, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 1830 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 6675 WHERE `proc_trackerid` = 922 AND `status` = 'Pending'; -- #CINV-5127 ($373.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 373.38, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 1712 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 151, `erp_invoice_id` = 6846 WHERE `proc_trackerid` = 730 AND `status` = 'Pending'; -- #CINV-4958 ($477.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 477.75, `balance_due` = 0.00, `customerID` = 151 WHERE `mgptracker_id` = 1543 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 797, `erp_invoice_id` = 2659 WHERE `proc_trackerid` = 5086 AND `status` = 'SENT'; -- #CINV-9273 ($300.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 300.85, `balance_due` = 0.00, `customerID` = 797 WHERE `mgptracker_id` = 5734 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 797, `erp_invoice_id` = 2845 WHERE `proc_trackerid` = 4862 AND `status` = 'SENT'; -- #CINV-9081 ($204.98)
UPDATE `mgp_maintracker` SET `amount_paid` = 204.98, `balance_due` = 0.00, `customerID` = 797 WHERE `mgptracker_id` = 5549 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 797, `erp_invoice_id` = 2911 WHERE `proc_trackerid` = 4786 AND `status` = 'SENT'; -- #CINV-8995 ($186.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.95, `balance_due` = 0.00, `customerID` = 797 WHERE `mgptracker_id` = 5483 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 797, `erp_invoice_id` = 2917 WHERE `proc_trackerid` = 4788 AND `status` = 'SENT'; -- #CINV-9012 ($181.67)
UPDATE `mgp_maintracker` SET `amount_paid` = 181.67, `balance_due` = 0.00, `customerID` = 797 WHERE `mgptracker_id` = 5477 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 797, `erp_invoice_id` = 2931 WHERE `proc_trackerid` = 4787 AND `status` = 'SENT'; -- #CINV-8998 ($184.18)
UPDATE `mgp_maintracker` SET `amount_paid` = 184.18, `balance_due` = 0.00, `customerID` = 797 WHERE `mgptracker_id` = 5463 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5958 WHERE `proc_trackerid` = 1702 AND `status` = 'Pending'; -- #CINV-5867 ($117.35)
UPDATE `mgp_maintracker` SET `amount_paid` = 117.35, `balance_due` = 0.00 WHERE `mgptracker_id` = 2432 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 344, `erp_invoice_id` = 5524 WHERE `proc_trackerid` = 2244 AND `status` = 'Pending'; -- #CINV-6311 ($102.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 102.20, `balance_due` = 0.00, `customerID` = 344 WHERE `mgptracker_id` = 2866 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 344, `erp_invoice_id` = 6026 WHERE `proc_trackerid` = 2446 AND `status` = 'SENT'; -- #CINV-5793 ($110.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 110.27, `balance_due` = 0.00, `customerID` = 344 WHERE `mgptracker_id` = 2363 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 344, `erp_invoice_id` = 6475 WHERE `proc_trackerid` = 1340 AND `status` = 'Pending'; -- #CINV-5329 ($126.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 126.42, `balance_due` = 0.00, `customerID` = 344 WHERE `mgptracker_id` = 1914 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 344, `erp_invoice_id` = 7005, `pharmacy_name` = 'SLIPPERY ROCK PHARMACY' WHERE `proc_trackerid` = 726 AND `status` = 'Pending'; -- #CINV4799 ($205.71)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.71, `balance_due` = 0.00, `customerID` = 344 WHERE `mgptracker_id` = 1384 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 652, `erp_invoice_id` = 2954 WHERE `proc_trackerid` = 4778 AND `status` = 'SENT'; -- #CINV-8972 ($260.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 260.44, `balance_due` = 0.00, `customerID` = 652 WHERE `mgptracker_id` = 5440 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 652, `erp_invoice_id` = 3031 WHERE `proc_trackerid` = 4723 AND `status` = 'SENT'; -- #CINV-8895 ($219.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 219.87, `balance_due` = 0.00, `customerID` = 652 WHERE `mgptracker_id` = 5363 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5262 WHERE `proc_trackerid` = 2548 AND `status` = 'SENT'; -- #CINV-6582 ($112.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 112.80, `balance_due` = 0.00 WHERE `mgptracker_id` = 3128 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 219, `erp_invoice_id` = 5931 WHERE `proc_trackerid` = 1703 AND `status` = 'Pending'; -- #CINV-5894 ($187.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 187.40, `balance_due` = 0.00, `customerID` = 219 WHERE `mgptracker_id` = 2459 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3999 WHERE `proc_trackerid` = 3975 AND `status` = 'SENT'; -- #CINV-7883 ($186.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 186.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 4393 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6724 WHERE `proc_trackerid` = 857 AND `status` = 'Pending'; -- #CINV-5079 ($184.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 184.16, `balance_due` = 0.00 WHERE `mgptracker_id` = 1663 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 468, `erp_invoice_id` = 5996 WHERE `proc_trackerid` = 2305 AND `status` = 'SENT'; -- #CINV-5826 ($130.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.40, `balance_due` = 0.00, `customerID` = 468 WHERE `mgptracker_id` = 2393 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 803, `erp_invoice_id` = 2660 WHERE `proc_trackerid` = 5087 AND `status` = 'SENT'; -- #CINV-9272 ($273.86)
UPDATE `mgp_maintracker` SET `amount_paid` = 273.86, `balance_due` = 0.00, `customerID` = 803 WHERE `mgptracker_id` = 5733 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 803, `erp_invoice_id` = 2811 WHERE `proc_trackerid` = 4863 AND `status` = 'SENT'; -- #CINV-9116 ($280.51)
UPDATE `mgp_maintracker` SET `amount_paid` = 280.51, `balance_due` = 0.00, `customerID` = 803 WHERE `mgptracker_id` = 5582 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 803, `erp_invoice_id` = 3108 WHERE `proc_trackerid` = 4964 AND `status` = 'SENT'; -- #CINV-8817 ($267.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 267.90, `balance_due` = 0.00, `customerID` = 803 WHERE `mgptracker_id` = 5286 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6698 WHERE `proc_trackerid` = 1005 AND `status` = 'Pending'; -- #CINV-5104 ($118.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.44, `balance_due` = 0.00 WHERE `mgptracker_id` = 1689 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 660, `erp_invoice_id` = 2730 WHERE `proc_trackerid` = 4963 AND `status` = 'SENT'; -- #CINV-9211 ($291.38)
UPDATE `mgp_maintracker` SET `amount_paid` = 291.38, `balance_due` = 0.00, `customerID` = 660 WHERE `mgptracker_id` = 5663 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 660, `erp_invoice_id` = 3738 WHERE `proc_trackerid` = 3896 AND `status` = 'SENT'; -- #CINV-8154 ($281.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 281.94, `balance_due` = 0.00, `customerID` = 660 WHERE `mgptracker_id` = 4655 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 660, `erp_invoice_id` = 3936 WHERE `proc_trackerid` = 3608 AND `status` = 'SENT'; -- #CINV-7946 ($251.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 251.27, `balance_due` = 0.00, `customerID` = 660 WHERE `mgptracker_id` = 4456 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 660, `erp_invoice_id` = 4236 WHERE `proc_trackerid` = 3371 AND `status` = 'SENT'; -- #CINV-7642 ($302.61)
UPDATE `mgp_maintracker` SET `amount_paid` = 302.61, `balance_due` = 0.00, `customerID` = 660 WHERE `mgptracker_id` = 4155 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 660, `erp_invoice_id` = 4427 WHERE `proc_trackerid` = 3213 AND `status` = 'SENT'; -- #CINV-7442 ($350.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 350.76, `balance_due` = 0.00, `customerID` = 660 WHERE `mgptracker_id` = 3964 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 549, `erp_invoice_id` = 5381 WHERE `proc_trackerid` = 2715 AND `status` = 'SENT'; -- #CINV-6458 ($452.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 452.00, `balance_due` = 0.00, `customerID` = 549 WHERE `mgptracker_id` = 3009 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 64, `erp_invoice_id` = 4985 WHERE `proc_trackerid` = 2653 AND `status` = 'SENT'; -- #CINV-6865 ($198.99)
UPDATE `mgp_maintracker` SET `amount_paid` = 198.99, `balance_due` = 0.00, `customerID` = 64 WHERE `mgptracker_id` = 3406 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 64, `erp_invoice_id` = 5862 WHERE `proc_trackerid` = 1729 AND `status` = 'Pending'; -- #CINV-5966 ($199.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 199.73, `balance_due` = 0.00, `customerID` = 64 WHERE `mgptracker_id` = 2528 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 64, `erp_invoice_id` = 6151 WHERE `proc_trackerid` = 1458 AND `status` = 'Pending'; -- #CINV-5668 ($185.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 185.50, `balance_due` = 0.00, `customerID` = 64 WHERE `mgptracker_id` = 2238 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 64, `erp_invoice_id` = 6538 WHERE `proc_trackerid` = 1006 AND `status` = 'Pending'; -- #CINV-5266 ($182.95)
UPDATE `mgp_maintracker` SET `amount_paid` = 182.95, `balance_due` = 0.00, `customerID` = 64 WHERE `mgptracker_id` = 1851 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 64, `erp_invoice_id` = 6867 WHERE `proc_trackerid` = 650 AND `status` = 'Pending'; -- #CINV-4937 ($205.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 205.12, `balance_due` = 0.00, `customerID` = 64 WHERE `mgptracker_id` = 1522 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 252, `erp_invoice_id` = 2566 WHERE `proc_trackerid` = 5170 AND `status` = 'SENT'; -- #CINV-9363 ($173.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 173.87, `balance_due` = 0.00, `customerID` = 252 WHERE `mgptracker_id` = 5822 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 252, `erp_invoice_id` = 5411 WHERE `proc_trackerid` = 2205 AND `status` = 'SENT'; -- #CINV-6428 ($193.26)
UPDATE `mgp_maintracker` SET `amount_paid` = 193.26, `balance_due` = 0.00, `customerID` = 252 WHERE `mgptracker_id` = 2979 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 252, `erp_invoice_id` = 5905 WHERE `proc_trackerid` = 1704 AND `status` = 'Pending'; -- #CINV-5920 ($332.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 332.45, `balance_due` = 0.00, `customerID` = 252 WHERE `mgptracker_id` = 2485 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 252, `erp_invoice_id` = 6967 WHERE `proc_trackerid` = 713 AND `status` = 'Pending'; -- #CINV-4837 ($131.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 131.66, `balance_due` = 0.00, `customerID` = 252 WHERE `mgptracker_id` = 1422 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 3992 WHERE `proc_trackerid` = 3981 AND `status` = 'SENT'; -- #CINV-7890 ($416.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 416.90, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 4400 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 4331 WHERE `proc_trackerid` = 3408 AND `status` = 'SENT'; -- #CINV-7543 ($449.76)
UPDATE `mgp_maintracker` SET `amount_paid` = 449.76, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 4060 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 4366 WHERE `proc_trackerid` = 3368 AND `status` = 'SENT'; -- #CINV-7506 ($267.19)
UPDATE `mgp_maintracker` SET `amount_paid` = 267.19, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 4025 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 4642 WHERE `proc_trackerid` = 3172 AND `status` = 'SENT'; -- #CINV-7223 ($529.01)
UPDATE `mgp_maintracker` SET `amount_paid` = 529.01, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 3749 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 5210 WHERE `proc_trackerid` = 2551 AND `status` = 'SENT'; -- #CINV-6634 ($758.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 758.47, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 3181 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 5536 WHERE `proc_trackerid` = 2550 AND `status` = 'SENT'; -- #CINV-6296 ($545.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 545.50, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 2854 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 6536 WHERE `proc_trackerid` = 1078 AND `status` = 'Pending'; -- #CINV-5268 ($512.14)
UPDATE `mgp_maintracker` SET `amount_paid` = 512.14, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 1853 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 6620 WHERE `proc_trackerid` = 1077 AND `status` = 'Pending'; -- #CINV-5181 ($308.51)
UPDATE `mgp_maintracker` SET `amount_paid` = 308.51, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 1767 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 33, `erp_invoice_id` = 6955 WHERE `proc_trackerid` = 1076 AND `status` = 'Pending'; -- #CINV-4849 ($746.73)
UPDATE `mgp_maintracker` SET `amount_paid` = 746.73, `balance_due` = 0.00, `customerID` = 33 WHERE `mgptracker_id` = 1434 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 515, `erp_invoice_id` = 5096 WHERE `proc_trackerid` = 2711 AND `status` = 'SENT'; -- #CINV-6752 ($330.55)
UPDATE `mgp_maintracker` SET `amount_paid` = 330.55, `balance_due` = 0.00, `customerID` = 515 WHERE `mgptracker_id` = 3295 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 335, `erp_invoice_id` = 3226 WHERE `proc_trackerid` = 4739 AND `status` = 'SENT'; -- #CINV-8695 ($500.49)
UPDATE `mgp_maintracker` SET `amount_paid` = 500.49, `balance_due` = 0.00, `customerID` = 335 WHERE `mgptracker_id` = 5168 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 771, `erp_invoice_id` = 2983 WHERE `proc_trackerid` = 5056 AND `status` = 'SENT'; -- #CINV-8944 ($161.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 161.42, `balance_due` = 0.00, `customerID` = 771 WHERE `mgptracker_id` = 5411 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 771, `erp_invoice_id` = 3249 WHERE `proc_trackerid` = 4740 AND `status` = 'SENT'; -- #CINV-8673 ($161.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 161.42, `balance_due` = 0.00, `customerID` = 771 WHERE `mgptracker_id` = 5145 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 297, `erp_invoice_id` = 5439 WHERE `proc_trackerid` = 2553 AND `status` = 'SENT'; -- #CINV-6399 ($358.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 358.15, `balance_due` = 0.00, `customerID` = 297 WHERE `mgptracker_id` = 2951 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 297, `erp_invoice_id` = 6315 WHERE `proc_trackerid` = 2552 AND `status` = 'SENT'; -- #CINV-5494 ($130.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.40, `balance_due` = 0.00, `customerID` = 297 WHERE `mgptracker_id` = 2074 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 390, `erp_invoice_id` = 3188 WHERE `proc_trackerid` = 4724 AND `status` = 'SENT'; -- #CINV-8736 ($517.27)
UPDATE `mgp_maintracker` SET `amount_paid` = 517.27, `balance_due` = 0.00, `customerID` = 390 WHERE `mgptracker_id` = 5206 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 390, `erp_invoice_id` = 3993 WHERE `proc_trackerid` = 3976 AND `status` = 'SENT'; -- #CINV-7889 ($566.97)
UPDATE `mgp_maintracker` SET `amount_paid` = 566.97, `balance_due` = 0.00, `customerID` = 390 WHERE `mgptracker_id` = 4399 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 390, `erp_invoice_id` = 5288 WHERE `proc_trackerid` = 2517 AND `status` = 'SENT'; -- #CINV-6553 ($491.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 491.36, `balance_due` = 0.00, `customerID` = 390 WHERE `mgptracker_id` = 3102 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 4314 WHERE `proc_trackerid` = 3485 AND `status` = 'SENT'; -- #CINV-7560 ($394.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 394.47, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 4077 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 4411 WHERE `proc_trackerid` = 3409 AND `status` = 'SENT'; -- #CINV-7460 ($120.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 120.05, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3980 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 4561 WHERE `proc_trackerid` = 3139 AND `status` = 'SENT'; -- #CINV-7305 ($149.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.56, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3830 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 4741 WHERE `proc_trackerid` = 3035 AND `status` = 'SENT'; -- #CINV-7120 ($149.92)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.92, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3650 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 4877 WHERE `proc_trackerid` = 3036 AND `status` = 'SENT'; -- #CINV-6978 ($224.34)
UPDATE `mgp_maintracker` SET `amount_paid` = 224.34, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3514 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 5066 WHERE `proc_trackerid` = 2805 AND `status` = 'SENT'; -- #CINV-6784 ($263.99)
UPDATE `mgp_maintracker` SET `amount_paid` = 263.99, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3325 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 5192 WHERE `proc_trackerid` = 2640 AND `status` = 'SENT'; -- #CINV-6652 ($149.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.74, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3199 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 551, `erp_invoice_id` = 5372 WHERE `proc_trackerid` = 2307 AND `status` = 'SENT'; -- #CINV-6467 ($149.74)
UPDATE `mgp_maintracker` SET `amount_paid` = 149.74, `balance_due` = 0.00, `customerID` = 551 WHERE `mgptracker_id` = 3018 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4241 WHERE `proc_trackerid` = 3481 AND `status` = 'SENT'; -- #CINV-7634 ($219.04)
UPDATE `mgp_maintracker` SET `amount_paid` = 219.04, `balance_due` = 0.00 WHERE `mgptracker_id` = 4150 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5908 WHERE `proc_trackerid` = 1705 AND `status` = 'Pending'; -- #CINV-5917 ($118.44)
UPDATE `mgp_maintracker` SET `amount_paid` = 118.44, `balance_due` = 0.00 WHERE `mgptracker_id` = 2482 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 3101 WHERE `proc_trackerid` = 4741 AND `status` = 'SENT'; -- #CINV-8824 ($428.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 428.75, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 5293 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 3950 WHERE `proc_trackerid` = 3982 AND `status` = 'SENT'; -- #CINV-7932 ($1235.98)
UPDATE `mgp_maintracker` SET `amount_paid` = 1235.98, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 4442 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 4237 WHERE `proc_trackerid` = 3676 AND `status` = 'SENT'; -- #CINV-7641 ($151.59)
UPDATE `mgp_maintracker` SET `amount_paid` = 151.59, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 4154 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 4282 WHERE `proc_trackerid` = 3410 AND `status` = 'SENT'; -- #CINV-7593 ($522.91)
UPDATE `mgp_maintracker` SET `amount_paid` = 522.91, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 4109 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 4696 WHERE `proc_trackerid` = 3173 AND `status` = 'SENT'; -- #CINV-7169 ($701.87)
UPDATE `mgp_maintracker` SET `amount_paid` = 701.87, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 3695 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 588, `erp_invoice_id` = 5129 WHERE `proc_trackerid` = 2662 AND `status` = 'SENT'; -- #CINV-6718 ($659.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 659.47, `balance_due` = 0.00, `customerID` = 588 WHERE `mgptracker_id` = 3262 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 671, `erp_invoice_id` = 2652 WHERE `proc_trackerid` = 5132 AND `status` = 'SENT'; -- #CINV-9280 ($146.89)
UPDATE `mgp_maintracker` SET `amount_paid` = 146.89, `balance_due` = 0.00, `customerID` = 671 WHERE `mgptracker_id` = 5741 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 671, `erp_invoice_id` = 2781 WHERE `proc_trackerid` = 5074 AND `status` = 'SENT'; -- #CINV-9144 ($144.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 144.36, `balance_due` = 0.00, `customerID` = 671 WHERE `mgptracker_id` = 5612 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5986 WHERE `proc_trackerid` = 1706 AND `status` = 'Pending'; -- #CINV-5839 ($130.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 130.40, `balance_due` = 0.00 WHERE `mgptracker_id` = 2403 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5240 WHERE `proc_trackerid` = 2525 AND `status` = 'SENT'; -- #CINV-6605 ($169.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 169.20, `balance_due` = 0.00 WHERE `mgptracker_id` = 3151 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 261, `erp_invoice_id` = 3340 WHERE `proc_trackerid` = 4877 AND `status` = 'SENT'; -- #CINV-8584 ($115.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 115.45, `balance_due` = 0.00, `customerID` = 261 WHERE `mgptracker_id` = 5054 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5161 WHERE `proc_trackerid` = 2654 AND `status` = 'SENT'; -- #CINV-6685 ($126.45)
UPDATE `mgp_maintracker` SET `amount_paid` = 126.45, `balance_due` = 0.00 WHERE `mgptracker_id` = 3230 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 611, `erp_invoice_id` = 3261 WHERE `proc_trackerid` = 4743 AND `status` = 'SENT'; -- #CINV-8661 ($114.23)
UPDATE `mgp_maintracker` SET `amount_paid` = 114.23, `balance_due` = 0.00, `customerID` = 611 WHERE `mgptracker_id` = 5133 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 456, `erp_invoice_id` = 4316 WHERE `proc_trackerid` = 3284 AND `status` = 'SENT'; -- #CINV-7558 ($273.36)
UPDATE `mgp_maintracker` SET `amount_paid` = 273.36, `balance_due` = 0.00, `customerID` = 456 WHERE `mgptracker_id` = 4075 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 667, `erp_invoice_id` = 4144 WHERE `proc_trackerid` = 3912 AND `status` = 'SENT'; -- #CINV-7735 ($133.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 133.10, `balance_due` = 0.00, `customerID` = 667 WHERE `mgptracker_id` = 4248 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 367, `erp_invoice_id` = 5927 WHERE `proc_trackerid` = 1731 AND `status` = 'Pending'; -- #CINV-5898 ($266.10)
UPDATE `mgp_maintracker` SET `amount_paid` = 266.10, `balance_due` = 0.00, `customerID` = 367 WHERE `mgptracker_id` = 2463 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 480, `erp_invoice_id` = 5913 WHERE `proc_trackerid` = 1707 AND `status` = 'Pending'; -- #CINV-5912 ($407.24)
UPDATE `mgp_maintracker` SET `amount_paid` = 407.24, `balance_due` = 0.00, `customerID` = 480 WHERE `mgptracker_id` = 2477 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 979, `erp_invoice_id` = 5187 WHERE `proc_trackerid` = 2655 AND `status` = 'SENT'; -- #CINV-6657 ($188.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 188.50, `balance_due` = 0.00, `customerID` = 979 WHERE `mgptracker_id` = 3204 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 345, `erp_invoice_id` = 7003 WHERE `proc_trackerid` = 523 AND `status` = 'Pending'; -- #CINV4801 ($1273.32)
UPDATE `mgp_maintracker` SET `amount_paid` = 1273.32, `balance_due` = 0.00, `customerID` = 345 WHERE `mgptracker_id` = 1386 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 300, `erp_invoice_id` = 5091 WHERE `proc_trackerid` = 2554 AND `status` = 'SENT'; -- #CINV-6758 ($160.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 160.00, `balance_due` = 0.00, `customerID` = 300 WHERE `mgptracker_id` = 3300 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5143 WHERE `proc_trackerid` = 2518 AND `status` = 'SENT'; -- #CINV-6704 ($195.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 195.60, `balance_due` = 0.00 WHERE `mgptracker_id` = 3248 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 266, `erp_invoice_id` = 3006 WHERE `proc_trackerid` = 4744 AND `status` = 'SENT'; -- #CINV-8921 ($338.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 338.16, `balance_due` = 0.00, `customerID` = 266 WHERE `mgptracker_id` = 5388 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5219 WHERE `proc_trackerid` = 2656 AND `status` = 'SENT'; -- #CINV-6625 ($164.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 164.20, `balance_due` = 0.00 WHERE `mgptracker_id` = 3172 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 844, `erp_invoice_id` = 2724, `pharmacy_name` = 'VILLAGE ROAD PHARMACY' WHERE `proc_trackerid` = 5098 AND `status` = 'SENT'; -- #CINV-9201 ($171.16)
UPDATE `mgp_maintracker` SET `amount_paid` = 171.16, `balance_due` = 0.00, `customerID` = 844 WHERE `mgptracker_id` = 5669 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 121, `erp_invoice_id` = 6861 WHERE `proc_trackerid` = 1027 AND `status` = 'Pending'; -- #CINV-4943 ($239.60)
UPDATE `mgp_maintracker` SET `amount_paid` = 239.60, `balance_due` = 0.00, `customerID` = 121 WHERE `mgptracker_id` = 1528 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 607, `erp_invoice_id` = 2920 WHERE `proc_trackerid` = 4850 AND `status` = 'SENT'; -- #CINV-9009 ($363.47)
UPDATE `mgp_maintracker` SET `amount_paid` = 363.47, `balance_due` = 0.00, `customerID` = 607 WHERE `mgptracker_id` = 5474 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 607, `erp_invoice_id` = 3039 WHERE `proc_trackerid` = 4849 AND `status` = 'SENT'; -- #CINV-8889 ($153.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 153.80, `balance_due` = 0.00, `customerID` = 607 WHERE `mgptracker_id` = 5355 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 607, `erp_invoice_id` = 3892 WHERE `proc_trackerid` = 3830 AND `status` = 'SENT'; -- #CINV-7992 ($110.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 110.20, `balance_due` = 0.00, `customerID` = 607 WHERE `mgptracker_id` = 4500 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 607, `erp_invoice_id` = 4570 WHERE `proc_trackerid` = 3168 AND `status` = 'SENT'; -- #CINV-7296 ($95.85)
UPDATE `mgp_maintracker` SET `amount_paid` = 95.85, `balance_due` = 0.00, `customerID` = 607 WHERE `mgptracker_id` = 3821 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 607, `erp_invoice_id` = 4895 WHERE `proc_trackerid` = 2927 AND `status` = 'SENT'; -- #CINV-6960 ($346.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 346.50, `balance_due` = 0.00, `customerID` = 607 WHERE `mgptracker_id` = 3496 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4126, `pharmacy_name` = 'WALSH PHARMACY.' WHERE `proc_trackerid` = 3829 AND `status` = 'SENT'; -- #CINV-7753 ($125.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 125.50, `balance_due` = 0.00 WHERE `mgptracker_id` = 4266 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 4274, `pharmacy_name` = 'WALSH PHARMACY.' WHERE `proc_trackerid` = 3828 AND `status` = 'SENT'; -- #CINV-7601 ($193.20)
UPDATE `mgp_maintracker` SET `amount_paid` = 193.20, `balance_due` = 0.00 WHERE `mgptracker_id` = 4117 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 44, `erp_invoice_id` = 5982 WHERE `proc_trackerid` = 1732 AND `status` = 'Pending'; -- #CINV-5843 ($137.65)
UPDATE `mgp_maintracker` SET `amount_paid` = 137.65, `balance_due` = 0.00, `customerID` = 44 WHERE `mgptracker_id` = 2407 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 433, `erp_invoice_id` = 5876 WHERE `proc_trackerid` = 2245 AND `status` = 'Pending'; -- #CINV-5951 ($375.90)
UPDATE `mgp_maintracker` SET `amount_paid` = 375.90, `balance_due` = 0.00, `customerID` = 433 WHERE `mgptracker_id` = 2514 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 6935, `pharmacy_name` = 'WEINSTEIN PHARMACY' WHERE `proc_trackerid` = 623 AND `status` = 'Pending'; -- #CINV-4869 ($578.56)
UPDATE `mgp_maintracker` SET `amount_paid` = 578.56, `balance_due` = 0.00 WHERE `mgptracker_id` = 1454 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2637, `pharmacy_name` = 'WEINSTEINS PHARMACY' WHERE `proc_trackerid` = 5144 AND `status` = 'SENT'; -- #CINV-9296 ($402.12)
UPDATE `mgp_maintracker` SET `amount_paid` = 402.12, `balance_due` = 0.00 WHERE `mgptracker_id` = 5756 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3831, `pharmacy_name` = 'WEINSTEINS PHARMACY' WHERE `proc_trackerid` = 3977 AND `status` = 'SENT'; -- #CINV-8074 ($2644.61)
UPDATE `mgp_maintracker` SET `amount_paid` = 2644.61, `balance_due` = 0.00 WHERE `mgptracker_id` = 4561 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5990 WHERE `proc_trackerid` = 1733 AND `status` = 'Pending'; -- #CINV-5835 ($351.00)
UPDATE `mgp_maintracker` SET `amount_paid` = 351.00, `balance_due` = 0.00 WHERE `mgptracker_id` = 2399 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2613 WHERE `proc_trackerid` = 5145 AND `status` = 'SENT'; -- #CINV-9317 ($63.59)
UPDATE `mgp_maintracker` SET `amount_paid` = 63.59, `balance_due` = 0.00 WHERE `mgptracker_id` = 5778 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2728 WHERE `proc_trackerid` = 4962 AND `status` = 'SENT'; -- #CINV-9198 ($236.09)
UPDATE `mgp_maintracker` SET `amount_paid` = 236.09, `balance_due` = 0.00 WHERE `mgptracker_id` = 5665 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3121 WHERE `proc_trackerid` = 4819 AND `status` = 'SENT'; -- #CINV-8803 ($150.07)
UPDATE `mgp_maintracker` SET `amount_paid` = 150.07, `balance_due` = 0.00 WHERE `mgptracker_id` = 5273 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3778 WHERE `proc_trackerid` = 3824 AND `status` = 'SENT'; -- #CINV-8112 ($387.75)
UPDATE `mgp_maintracker` SET `amount_paid` = 387.75, `balance_due` = 0.00 WHERE `mgptracker_id` = 4615 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 3865 WHERE `proc_trackerid` = 3718 AND `status` = 'SENT'; -- #CINV-8021 ($70.93)
UPDATE `mgp_maintracker` SET `amount_paid` = 70.93, `balance_due` = 0.00 WHERE `mgptracker_id` = 4527 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 347, `erp_invoice_id` = 6944, `pharmacy_name` = 'WELLNESS PLUS PHARMACY' WHERE `proc_trackerid` = 725 AND `status` = 'Pending'; -- #CINV-4859 ($194.70)
UPDATE `mgp_maintracker` SET `amount_paid` = 194.70, `balance_due` = 0.00, `customerID` = 347 WHERE `mgptracker_id` = 1445 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 5241 WHERE `proc_trackerid` = 2381 AND `status` = 'SENT'; -- #CINV-6603 ($255.46)
UPDATE `mgp_maintracker` SET `amount_paid` = 255.46, `balance_due` = 0.00 WHERE `mgptracker_id` = 3150 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 271, `erp_invoice_id` = 5899 WHERE `proc_trackerid` = 1734 AND `status` = 'Pending'; -- #CINV-5927 ($193.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 193.50, `balance_due` = 0.00, `customerID` = 271 WHERE `mgptracker_id` = 2491 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 990, `erp_invoice_id` = 2612, `pharmacy_name` = 'WIL - SAV DRUGS' WHERE `proc_trackerid` = 5173 AND `status` = 'SENT'; -- #CINV-9320 ($411.94)
UPDATE `mgp_maintracker` SET `amount_paid` = 411.94, `balance_due` = 0.00, `customerID` = 990 WHERE `mgptracker_id` = 5779 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 736, `erp_invoice_id` = 3787 WHERE `proc_trackerid` = 3890 AND `status` = 'SENT'; -- #CINV-8102 ($203.66)
UPDATE `mgp_maintracker` SET `amount_paid` = 203.66, `balance_due` = 0.00, `customerID` = 736 WHERE `mgptracker_id` = 4606 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `erp_invoice_id` = 2828 WHERE `proc_trackerid` = 5135 AND `status` = 'Pending'; -- #CINV-9100 ($430.52)
UPDATE `mgp_maintracker` SET `amount_paid` = 430.52, `balance_due` = 0.00, `customerID` = 409 WHERE `mgptracker_id` = 5565 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 409, `erp_invoice_id` = 4977 WHERE `proc_trackerid` = 2657 AND `status` = 'SENT'; -- #CINV-6874 ($673.50)
UPDATE `mgp_maintracker` SET `amount_paid` = 673.50, `balance_due` = 0.00, `customerID` = 409 WHERE `mgptracker_id` = 3414 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 409, `erp_invoice_id` = 5034 WHERE `proc_trackerid` = 2625 AND `status` = 'SENT'; -- #CINV-6816 ($175.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 175.15, `balance_due` = 0.00, `customerID` = 409 WHERE `mgptracker_id` = 3357 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 512, `erp_invoice_id` = 2762 WHERE `proc_trackerid` = 5175 AND `status` = 'SENT'; -- #CINV-9160 ($226.21)
UPDATE `mgp_maintracker` SET `amount_paid` = 226.21, `balance_due` = 0.00, `customerID` = 512 WHERE `mgptracker_id` = 5631 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 512, `erp_invoice_id` = 2843 WHERE `proc_trackerid` = 5174 AND `status` = 'SENT'; -- #CINV-9087 ($358.83)
UPDATE `mgp_maintracker` SET `amount_paid` = 358.83, `balance_due` = 0.00, `customerID` = 512 WHERE `mgptracker_id` = 5551 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 512, `erp_invoice_id` = 3794 WHERE `proc_trackerid` = 4045 AND `status` = 'SENT'; -- #CINV-8094 ($237.57)
UPDATE `mgp_maintracker` SET `amount_paid` = 237.57, `balance_due` = 0.00, `customerID` = 512 WHERE `mgptracker_id` = 4598 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 624, `erp_invoice_id` = 2788 WHERE `proc_trackerid` = 5176 AND `status` = 'SENT'; -- #CINV-9138 ($355.21)
UPDATE `mgp_maintracker` SET `amount_paid` = 355.21, `balance_due` = 0.00, `customerID` = 624 WHERE `mgptracker_id` = 5605 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 98, `erp_invoice_id` = 5106 WHERE `proc_trackerid` = 2526 AND `status` = 'SENT'; -- #CINV-6741 ($220.05)
UPDATE `mgp_maintracker` SET `amount_paid` = 220.05, `balance_due` = 0.00, `customerID` = 98 WHERE `mgptracker_id` = 3285 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 103, `erp_invoice_id` = 5199 WHERE `proc_trackerid` = 2658 AND `status` = 'SENT'; -- #CINV-6645 ($179.40)
UPDATE `mgp_maintracker` SET `amount_paid` = 179.40, `balance_due` = 0.00, `customerID` = 103 WHERE `mgptracker_id` = 3192 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 103, `erp_invoice_id` = 6011 WHERE `proc_trackerid` = 1735 AND `status` = 'Pending'; -- #CINV-5811 ($230.80)
UPDATE `mgp_maintracker` SET `amount_paid` = 230.80, `balance_due` = 0.00, `customerID` = 103 WHERE `mgptracker_id` = 2378 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 29, `erp_invoice_id` = 3239 WHERE `proc_trackerid` = 4745 AND `status` = 'SENT'; -- #CINV-8683 ($127.42)
UPDATE `mgp_maintracker` SET `amount_paid` = 127.42, `balance_due` = 0.00, `customerID` = 29 WHERE `mgptracker_id` = 5155 AND `credit_applied` = 0.00;
UPDATE `process_tracker` SET `status` = 'PAID', `customer_id` = 854, `erp_invoice_id` = 2624 WHERE `proc_trackerid` = 5110 AND `status` = 'SENT'; -- #CINV-9306 ($306.15)
UPDATE `mgp_maintracker` SET `amount_paid` = 306.15, `balance_due` = 0.00, `customerID` = 854 WHERE `mgptracker_id` = 5767 AND `credit_applied` = 0.00;

COMMIT;
