-- Widen columns that were shorter than the DICOM values or settings stored in them.  install.sql
-- already creates new databases this way; run this once on older ones:
--   mysql -u root primal < upgrade_widen_columns.sql
--
--   patient.pname    128 -> 194  full DICOM Patient Name, including the other-alphabet parts
--   patient.pid       38 -> 64   DICOM Patient ID maximum
--   series.Modality    4 -> 16   DICOM Modality maximum (e.g. RTSTRUCT, RTDOSE)
--   send.tdest        38 -> 64   same size as conf_send.send_name, which it is copied from
-- Each column keeps its other settings; pname and pid stay part of patient's primary key.
use primal;
ALTER TABLE patient MODIFY pname varchar(194);
ALTER TABLE patient MODIFY pid varchar(64) not null;
ALTER TABLE series  MODIFY Modality varchar(16);
ALTER TABLE send    MODIFY tdest varchar(64) not null;
