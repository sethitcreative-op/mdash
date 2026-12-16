<?php
/**
 * Shared Aging Report Service
 *
 * Single source of truth for:
 * - America/New_York (US/Eastern) date, month-boundary & DST-safe age calculations
 * - Customer payment terms (AUTOPAY, NET15, NET30, CUSTOM) & invoice snapshot terms
 * - Pharmacy name & invoice number normalization (ID-first join, normalized name fallback)
 * - Monthly terms-based aging (due_date entry month, as_of_date freezing, multi-month carry-over)
 * - Early (prepayment), on-time, partial, late, and overpayment handling
 * - Open/Closed monthly snapshots, due date overrides, terms edits & audit logging
 */

date_default_timezone_set('America/New_York');

const AGING_TIMEZONE = 'America/New_York';
const AGING_DEFAULT_TERMS_DAYS = 30;
const AGING_DEFAULT_TERMS_LABEL = 'NET30';
const AGING_DEFAULT_AUTOPAY_DAYS = 8;
const AGING_DEFAULT_AS_OF_DAY = 31;


require_once __DIR__ . '/aging/aging_helpers.php';
require_once __DIR__ . '/aging/aging_calculator.php';
require_once __DIR__ . '/aging/aging_repository.php';
require_once __DIR__ . '/aging/aging_workflow.php';
