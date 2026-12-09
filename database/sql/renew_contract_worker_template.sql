-- =====================================================================
-- Contract renewal template for contract_worker (PLKS renewal batches)
--
-- Run on the WORKER database (worker_db), not e_salary.
-- Run the whole file in ONE session (phpMyAdmin SQL tab, HeidiSQL, etc.)
-- because it uses temporary tables.
--
-- Rules:
--   con_start = PLKS / SP expiry + 1 day
--   con_end   = con_start + 1 year - 1 day
--   con_wkr_entrydate copied from the worker's latest contract
--     (falls back to workers.wkr_entrydate)
--
-- Steps:
--   1. Paste list A (worker ID / passport / CLAB no) into tmp_worker_clab
--   2. Paste list B (name / passport / PLKS exp) into tmp_plks
--   3. Run everything down to the CHECKS section and read the results
--   4. Fix the pasted data if needed, then run the INSERT section
-- =====================================================================

SET @created_by = 1039;   -- user ID stored in con_created_by


-- ---------------------------------------------------------------------
-- 1. LIST A: worker ID, passport, CLAB no
--    (in the ticket PDF the first two headers are swapped: the first
--     column is the worker ID, the second is the passport)
--
--    Excel helper, columns A=worker ID, B=passport, C=CLAB no:
--      ="("&A2&",'"&TRIM(B2)&"','"&TRIM(C2)&"'),"
--    End the last row with ; instead of ,
-- ---------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tmp_worker_clab;
CREATE TEMPORARY TABLE tmp_worker_clab (
    wkr_id  INT         NOT NULL PRIMARY KEY,
    passno  VARCHAR(30) NOT NULL,
    clab_no VARCHAR(20) NOT NULL,
    KEY (passno)
);

INSERT INTO tmp_worker_clab (wkr_id, passno, clab_no) VALUES
(140312,'A00324191','CLAB001331'),   -- sample row, replace
(140215,'A00511167','CLAB004590');   -- sample row, replace


-- ---------------------------------------------------------------------
-- 2. LIST B: name, passport, PLKS / SP expiry (dd/mm/yyyy, as in the PDF)
--
--    Excel helper, columns A=name, B=passport, D=PLKS/SP EXP:
--      ="('"&TRIM(B2)&"','"&SUBSTITUTE(TRIM(A2),"'","''")&"','"&TEXT(D2,"dd/mm/yyyy")&"'),"
--    End the last row with ; instead of ,
-- ---------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tmp_plks;
CREATE TEMPORARY TABLE tmp_plks (
    passno   VARCHAR(30)  NOT NULL PRIMARY KEY,
    fw_name  VARCHAR(150) NOT NULL,
    plks_exp VARCHAR(10)  NOT NULL
);

INSERT INTO tmp_plks (passno, fw_name, plks_exp) VALUES
('A00324191','KHAN MD AYUB','02/12/2026'),        -- sample row, replace
('A00511167','HOSSIAN MOBAREK','30/11/2026');     -- sample row, replace


-- ---------------------------------------------------------------------
-- Build the renewal list (joined on passport, dates calculated)
-- ---------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tmp_renewal;
CREATE TEMPORARY TABLE tmp_renewal AS
SELECT
    a.wkr_id,
    a.clab_no,
    a.passno,
    b.fw_name,
    STR_TO_DATE(b.plks_exp, '%d/%m/%Y')                                         AS plks_exp,
    STR_TO_DATE(b.plks_exp, '%d/%m/%Y') + INTERVAL 1 DAY                        AS con_start,
    STR_TO_DATE(b.plks_exp, '%d/%m/%Y') + INTERVAL 1 DAY + INTERVAL 1 YEAR - INTERVAL 1 DAY AS con_end
FROM tmp_worker_clab a
JOIN tmp_plks b ON b.passno = a.passno;


-- =====================================================================
-- CHECKS (read-only). Each query should ideally return no rows.
-- =====================================================================

-- C1. In list B but no worker ID in list A (these are NOT renewed)
SELECT b.passno, b.fw_name, b.plks_exp
FROM tmp_plks b
LEFT JOIN tmp_worker_clab a ON a.passno = b.passno
WHERE a.wkr_id IS NULL;

-- C2. In list A but no PLKS date in list B (these are NOT renewed)
SELECT a.wkr_id, a.passno, a.clab_no
FROM tmp_worker_clab a
LEFT JOIN tmp_plks b ON b.passno = a.passno
WHERE b.passno IS NULL;

-- C3. Per-worker warnings. Rows marked SKIP are left out by the INSERT;
--     everything else is inserted as listed, so fix the pasted data first
--     if a warning means the list is wrong (e.g. a typo in the PLKS year).
SELECT
    t.wkr_id, t.fw_name, t.clab_no, t.passno, t.plks_exp, t.con_start, t.con_end,
    CONCAT_WS(' | ',
        IF(w.wkr_id IS NULL,                         'SKIP: worker ID not in workers', NULL),
        IF(ct.ctr_clab_no IS NULL,                   'SKIP: CLAB no not in contractors', NULL),
        IF(t.clab_no = 'CLAB000000',                 'SKIP: CLAB000000 is CLAB itself', NULL),
        IF(t.plks_exp IS NULL,                       'SKIP: PLKS date not dd/mm/yyyy', NULL),
        IF(t.plks_exp NOT BETWEEN CURDATE() - INTERVAL 6 MONTH AND CURDATE() + INTERVAL 6 MONTH,
                                                     'SKIP: PLKS exp more than 6 months from today (typo in year?)', NULL),
        IF(EXISTS (SELECT 1 FROM contract_worker c
                    WHERE c.con_wkr_id = t.wkr_id
                      AND COALESCE(c.con_end_new, c.con_end) >= t.con_start + INTERVAL 6 MONTH),
                                                     'SKIP: already renewed', NULL),
        IF(w.wkr_id IS NOT NULL AND w.wkr_entrydate IS NULL
           AND NOT EXISTS (SELECT 1 FROM contract_worker c WHERE c.con_wkr_id = t.wkr_id),
                                                     'SKIP: no entry date anywhere', NULL),
        IF(TRIM(w.wkr_passno) <> t.passno,           CONCAT('passport in system: ', w.wkr_passno, ' (new passport?)'), NULL),
        IF(w.wkr_currentemp <> t.clab_no,            CONCAT('employer in system: ', w.wkr_currentemp), NULL),
        IF(DATE(w.wkr_permitexp) <> t.plks_exp,      CONCAT('PLKS exp in system: ', DATE(w.wkr_permitexp)), NULL),
        IF((SELECT c.con_ctr_clab_no FROM contract_worker c
             WHERE c.con_wkr_id = t.wkr_id
             ORDER BY COALESCE(c.con_end_new, c.con_end) DESC, c.con_id DESC LIMIT 1) <> t.clab_no,
                                                     'CLAB no differs from last contract', NULL)
    ) AS warnings
FROM tmp_renewal t
LEFT JOIN workers w      ON w.wkr_id = t.wkr_id
LEFT JOIN contractors ct ON ct.ctr_clab_no = t.clab_no
HAVING warnings <> ''
ORDER BY t.clab_no, t.wkr_id;

-- C4. Summary per CLAB no (rows in the renewal list, before skips)
SELECT clab_no, COUNT(*) AS workers, MIN(con_start) AS first_start, MAX(con_end) AS last_end
FROM tmp_renewal
GROUP BY clab_no
ORDER BY clab_no;


-- =====================================================================
-- INSERT
-- =====================================================================
START TRANSACTION;

INSERT INTO contract_worker
    (con_ctr_clab_no, con_wkr_id, con_wkr_passno, con_wkr_entrydate,
     con_period, con_start, con_end, con_end_new, con_created_at, con_created_by)
SELECT
    t.clab_no,
    t.wkr_id,
    t.passno,
    COALESCE(
        (SELECT c.con_wkr_entrydate FROM contract_worker c
          WHERE c.con_wkr_id = t.wkr_id
          ORDER BY COALESCE(c.con_end_new, c.con_end) DESC, c.con_id DESC
          LIMIT 1),
        w.wkr_entrydate),
    12,
    t.con_start,
    t.con_end,
    NULL,
    NOW(),
    @created_by
FROM tmp_renewal t
JOIN workers w      ON w.wkr_id = t.wkr_id
JOIN contractors ct ON ct.ctr_clab_no = t.clab_no
WHERE t.clab_no <> 'CLAB000000'
  AND t.plks_exp BETWEEN CURDATE() - INTERVAL 6 MONTH AND CURDATE() + INTERVAL 6 MONTH
  -- already renewed: has a contract running 6+ months past the new start.
  -- Also makes the file safe to run twice.
  AND NOT EXISTS (
      SELECT 1 FROM contract_worker c
       WHERE c.con_wkr_id = t.wkr_id
         AND COALESCE(c.con_end_new, c.con_end) >= t.con_start + INTERVAL 6 MONTH
  )
  AND (w.wkr_entrydate IS NOT NULL
       OR EXISTS (SELECT 1 FROM contract_worker c WHERE c.con_wkr_id = t.wkr_id));

SELECT ROW_COUNT() AS inserted_rows;   -- compare with C4 total minus the SKIP rows in C3

COMMIT;   -- or ROLLBACK; if inserted_rows is not what you expect
