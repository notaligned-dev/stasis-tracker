CREATE DATABASE stasis_hosting_source CHARACTER SET utf8mb4;
CREATE DATABASE stasis_hosting_restore CHARACTER SET utf8mb4;
CREATE USER 'stasis_hosting'@'%' IDENTIFIED BY 'hosting-fixture';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES
    ON stasis_hosting_source.* TO 'stasis_hosting'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES
    ON stasis_hosting_restore.* TO 'stasis_hosting'@'%';
