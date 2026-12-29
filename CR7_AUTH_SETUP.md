# CR7 STORE customer registration and login

## Customer flow
- Customers without a saved language first see the Arabic/English language picker.
- Choosing a language deletes the picker message and opens the registration/login welcome screen.
- Registration collects first name, last name, unique email, then the customer's own Telegram-shared phone contact.
- Login collects the customer's own Telegram-shared phone contact and sends a six-digit code to the email stored for that phone.
- Login codes are hashed in MySQL, expire after 10 minutes, allow at most five attempts, and can be requested once per minute.
- Customers must be authenticated before using store, wallet, FOX, or other bot callbacks.
- Successful registration or login opens the CR7 STORE menu.

## Railway email configuration
Set these variables in Railway -> kilwa-bot -> production -> Variables:
- CR7_SMTP_HOST: SMTP server hostname.
- CR7_SMTP_PORT: usually 587 for STARTTLS or 465 for implicit SSL.
- CR7_SMTP_SECURE: tls for port 587 or ssl for port 465.
- CR7_SMTP_USER: SMTP username.
- CR7_SMTP_PASS: SMTP password or provider app password.
- CR7_SMTP_FROM_EMAIL: verified sender address.
- CR7_SMTP_FROM_NAME: sender display name, e.g. CR7 Store.

Never commit SMTP credentials to GitHub or send them in Telegram/chat. The sender address must be authorized by the email provider.

## Database
On startup, the bot creates additive tables cr7_accounts, cr7_auth_pending, and cr7_auth_codes. Existing wallet and store tables are not modified.
