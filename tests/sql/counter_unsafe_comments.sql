-- The member's label; it is :unknown, or is it?
INSERT INTO counter (label) /* don't split; :unknown */ VALUES (:label);
/* It isn't
   read; :unknown */
INSERT INTO counter (label) VALUES ('it''s; :label'); -- done; :unknown
