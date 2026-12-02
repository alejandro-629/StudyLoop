# Storing passwords

Never store passwords in plain text or with a fast hash such as SHA-256.

## Use a password hashing function

bcrypt, scrypt and Argon2id are slow on purpose and salt every password.

## Rehash on login

When the cost factor is raised, check the stored hash after a successful login and rehash the password with the new settings.

## Limit guessing

Throttle failed sign-ins per account and per IP address, and never reveal whether the email or the password was wrong.
