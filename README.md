\# GreenLoop – Recycling Pickup Coordinator



CS344 Web Engineering · \*\*Assignment 2 (PHP and Fetch application)\*\*



| | |

|---|---|

| Student | Rida Shah · 507831 · BESE-15B |

| Assigned idea | \*\*#19 Recycling Pickup Coordinator\*\* |

| Working app URL | \*\*<< TODO: paste your deployed URL here >>\*\* |

| Repository | https://github.com/Ridanawaz2701/GreenLoop-PHP |



This extends the Assignment 1 app (same problem, same slot and request records, same green visual identity) with a PHP 8.5 backend, a SQLite database, JSON endpoints and a Fetch-driven interface.



\## What it does



Residents browse weekly recycling pickup slots, request a pickup, and later edit or cancel their own requests. Slots and requests live in the database, and every rule from Assignment 1 (capacity, accepted materials, load limit, duplicates, same-day clash) is now enforced \*\*on the server\*\*.



\## Requirements



\- PHP 8.5 with the `pdo\_sqlite` extension (on by default in the official builds and in XAMPP). PHP 8.3+ also runs it.

\- No Composer packages, no frameworks.



\## Run it locally (exact steps)



```bash

git clone https://github.com/Ridanawaz2701/GreenLoop-PHP.git

cd GreenLoop-PHP



php database/seed.php            # creates database/greenloop.sqlite with the schema and 8 sample slots

php -S localhost:8000 -t public  # starts the app

```



Open <http://localhost:8000>. To reset the data at any time: `php database/seed.php --fresh`.



(XAMPP: put the folder in `htdocs`, run `php database/seed.php` once, and open `http://localhost/GreenLoop/public/`.)



\## Run the tests



```bash

php tests/run\_tests.php

```



The script starts its own temporary server and a throwaway database (your real data is untouched) and sends real HTTP requests with two separate sessions. Expected ending: `19 passed, 0 failed`.



| # | Case | Expected |

|---|---|---|

| T1 / T1b | Missing, invalid and wrong-typed input | `422` with an error per field |

| T2 | Valid create | `201`, credit calculated by the server |

| T3 | Update own request | `200`, values and credit recalculated |

| T4a–c | Another session edits / deletes / lists my request | `403`, `403`, not listed |

| T5a–b | POST without CSRF token, DELETE with wrong token | `403` |

| T6a–d | Full slot, unaccepted material, overweight load, duplicate | `422` |

| T7a–c | SQL-injection-style filter, `<script>` in a name, page output | safe: no rows / escaped / no user data in HTML |

| T8 / T8b | Cancel own request (place returns to the slot), cancel missing id | `200` / `404` |

| T9 | Unsupported HTTP method | `405` |



\## JSON API



| Endpoint | Method | Purpose |

|---|---|---|

| `api/meta.php` | GET | Materials, zones, CSRF token |

| `api/slots.php?zone=\&day=\&material=\&q=\&available=1` | GET | Filtered slots with live `space\_left` |

| `api/requests.php` | GET | The current session's requests |

| `api/requests.php` | POST | Create a request (JSON body) |

| `api/requests.php?id=N` | PUT | Update one of my requests |

| `api/requests.php?id=N` | DELETE | Cancel one of my requests |



POST/PUT/DELETE need the `X-CSRF-Token` header. Errors are JSON: `{ "ok": false, "message": "...", "errors": { "field": "..." } }` with status 400, 403, 404, 405, 415, 422 or 500.



\## Interface states (Fetch + async/await)



Slots and "My requests" each show \*\*loading\*\*, \*\*empty\*\*, \*\*error (with Try again)\*\* and \*\*success\*\* states without reloading the page. Filtering is debounced and stale responses are ignored. The form disables its button while saving and shows server validation messages under each field.



\## Security summary



Prepared statements everywhere · server-side validation · `textContent`/`htmlspecialchars`/JSON-escaping for output · session-bound ownership (`403` on other people's requests) · CSRF header token · Content-Security-Policy · `HttpOnly` + `SameSite` cookie · transaction around capacity checks. Browser storage keeps only the last zone filter and the "only slots with space" checkbox. Details are in `DESIGN\_NOTE.md`.



\## Files



| Path | Purpose |

|---|---|

| `public/index.php` | Page (sets security headers, embeds CSRF token) |

| `public/app.js`, `public/styles.css` | Fetch client and Assignment 1 styling |

| `public/api/\*.php` | JSON endpoints |

| `src/bootstrap.php` | PDO connection, session, CSRF, JSON/error helpers |

| `src/service.php` | Validation, business rules, CRUD queries |

| `database/schema.sql`, `database/seed.php` | Schema and seed script |

| `tests/run\_tests.php` | HTTP test suite |

| `Dockerfile` | Optional deployment on a Docker host |

| `DESIGN\_NOTE.md` | Design, client vs server, protections |



\## Deploying



GitHub Pages cannot run PHP. Use a host that runs PHP or Docker (for example Render with the included `Dockerfile`, or any PHP host with `pdo\_sqlite`; on a plain PHP host run `php database/seed.php` once, or open the seed through SSH/console). Set nothing secret: the app has no credentials. On Render's free tier the SQLite file is recreated on each restart, which is fine for demo data.



\## Screenshots



\*\*Desktop – slots list loaded from `api/slots.php`\*\*



<p><img src="screenshots/desktop.png" alt="Desktop view" width="760"></p>



\*\*Mobile (390 px wide)\*\*



<p><img src="screenshots/mobile.png" alt="Mobile view" width="300"></p>



\*\*Loading state (slots request in progress)\*\*



<p><img src="screenshots/loading-state.png" alt="Loading state" width="760"></p>



\*\*Empty state (no slots match the filters)\*\*



<p><img src="screenshots/empty-state.png" alt="Empty state" width="760"></p>



\*\*Error state (server unreachable, with "Try again")\*\*



<p><img src="screenshots/error-state.png" alt="Error state" width="760"></p>



\*\*Server-side validation errors shown under the fields\*\*



<p><img src="screenshots/validation-errors.png" alt="Validation errors" width="760"></p>



\*\*Successful create, then "My requests"\*\*



<p><img src="screenshots/create-success.png" alt="Create success" width="380"></p>



\*\*Editing an existing request (PUT)\*\*



<p><img src="screenshots/edit.png" alt="Edit request" width="760"></p>



\*\*Test run: 19 passed, 0 failed\*\*



<p><img src="screenshots/tests.png" alt="Tests passing" width="760"></p>



(Assignment 1 screenshots are kept in `screenshots/assignment1/`.)



\## Attribution and AI disclosure



AI assistance (Claude by Anthropic) was used to help write this extension. I reviewed, ran and tested it and can explain it. No third-party libraries or templates. All data is fictional; the repository contains no credentials or private data.

