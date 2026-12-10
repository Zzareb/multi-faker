-- Billing demo schema (MySQL). CRM ids are plain columns: the apps have separate databases.
CREATE TABLE account (
    id INT AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(30) NOT NULL UNIQUE,
    crm_customer_id INT NOT NULL,
    billing_email VARCHAR(180) NOT NULL,
    company VARCHAR(180) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Reference data: not loaded by multi-faker, looked up with "@billing.currency[code=EUR]".
CREATE TABLE currency (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code CHAR(3) NOT NULL UNIQUE,
    label VARCHAR(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO currency (code, label) VALUES ('EUR', 'Euro'), ('USD', 'US dollar'), ('GBP', 'Pound sterling');

CREATE TABLE invoice (
    id INT AUTO_INCREMENT PRIMARY KEY,
    number VARCHAR(30) NOT NULL UNIQUE,
    account_id INT NOT NULL,
    amount_cents INT NOT NULL,
    issued_at DATETIME NOT NULL,
    status VARCHAR(20) NOT NULL,
    sales_agent VARCHAR(100),
    currency_id INT NOT NULL,
    CONSTRAINT fk_invoice_currency FOREIGN KEY (currency_id) REFERENCES currency (id),
    CONSTRAINT fk_invoice_account FOREIGN KEY (account_id) REFERENCES account (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
