# Run CampusHub on Windows XAMPP

1. Extract the package to `C:\xampp\htdocs\campusHub`.
2. Start MySQL in XAMPP. In phpMyAdmin create a database named `campushub_db` and import `backend/schema.sql`. This is an empty schema. Existing data is not included.
3. Create a MySQL account with privileges on that database, or use your existing database account.
4. Enable Apache modules `rewrite` and `env`, and PHP extensions `mysqli`, `mbstring`, `openssl` and `fileinfo`. Ensure Apache can write to `backend/storage`.
5. Add the following to Apache's configuration. Replace the example database password and key. Generate the key with `C:\xampp\php\php.exe -r "echo base64_encode(random_bytes(32));"`. Keep it stable and private.

```apache
Listen 8080
<VirtualHost *:8080>
    DocumentRoot "C:/xampp/htdocs/campusHub"
    <Directory "C:/xampp/htdocs/campusHub">
        AllowOverride All
        Require all granted
    </Directory>
    SetEnv CH_DB_HOST 127.0.0.1
    SetEnv CH_DB_PORT 3306
    SetEnv CH_DB_NAME campushub_db
    SetEnv CH_DB_USER campushub
    SetEnv CH_DB_PASS "replace-with-db-password"
    SetEnv CH_APP_KEY "replace-with-generated-key"
</VirtualHost>
```

6. Restart Apache. Open http://localhost:8080/ . Root deployment is required by the current frontend URLs.
7. Create the administrator from a command prompt using the same database and application key environment variables. Run `C:\xampp\php\php.exe C:\xampp\htdocs\campusHub\backend\scripts\create_admin.php` and follow the prompts. Use http://localhost:8080/admin/login.html to sign in.

Keep the backend's `.htaccess` in place. For public deployment, use HTTPS, secure cookies and a dedicated database account. Keep the application key and database credentials out of the deployment archive.
