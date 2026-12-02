# Storing passwords

Never store passwords in plain text or with a fast hash such as SHA-256.

## Use a password hashing function

bcrypt, scrypt and Argon2id are slow on purpose and salt every password.
