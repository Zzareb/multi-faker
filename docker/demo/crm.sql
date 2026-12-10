-- CRM demo schema (PostgreSQL)
CREATE TABLE category (
    id SERIAL PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    label VARCHAR(100) NOT NULL,
    parent_id INT REFERENCES category (id)
);

CREATE TABLE customer (
    id SERIAL PRIMARY KEY,
    email VARCHAR(180) NOT NULL UNIQUE,
    company VARCHAR(180) NOT NULL,
    category_id INT REFERENCES category (id),
    portal_user_id UUID,
    referred_by_id INT REFERENCES customer (id),
    created_at TIMESTAMP NOT NULL DEFAULT now()
);

CREATE TABLE contact (
    id SERIAL PRIMARY KEY,
    customer_id INT NOT NULL REFERENCES customer (id),
    name VARCHAR(180) NOT NULL,
    email VARCHAR(180),
    role VARCHAR(50)
);

CREATE TABLE agent (
    id SERIAL PRIMARY KEY,
    sso_id UUID NOT NULL,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(180) NOT NULL UNIQUE,
    first_name VARCHAR(100),
    last_name VARCHAR(100)
);
