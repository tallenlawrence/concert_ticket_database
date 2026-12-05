# ConcertTicketDB Manager

A local web interface for the ConcertTicketDB MySQL database.

## Setup
1. Install **MySQL Server** and **MySQL Workbench**, and make sure the MySQL service is running.
2. In Workbench, connect as `root`, open `ConcertTicketDB.sql` (File > Open SQL Script) and run the whole script (lightning bolt). Re-run it any time you want to reset the data. **Re-import after updating the files**, so the staff permissions match the new Permissions page.
3. Edit `db.php` and set `$pass` to your MySQL root password.
4. Put `index.php` and `db.php` in the same folder and serve it (PHP with `mysqli` is required). Either:
   - **XAMPP, Apache only:** copy both files into `C:\xampp\htdocs\my_site\`, start only **Apache** (leave XAMPP's MySQL stopped), and open `http://localhost/my_site/index.php`; or
   - **PHP built-in server:** run `C:\xampp\php\php.exe -S localhost:8000 -t C:\path\to\folder` (or `php -S localhost:8000 -t ...`), then open `http://localhost:8000/index.php`. The folder after `-t` must contain `index.php`.

## Using the site
**Events** (staff and manager)
- Lists every event, soonest first: date, time, artists, venue, location, tickets sold, and status (Upcoming / Sold out / Past).
- **Find Events:** pick a **state** and/or an **artist** to filter. *Clear filters* shows everything again.
- **Add / edit an event:** click *+ Add new event* (or *Edit* on a row). Pick the date and start time, choose the venue, and add artists by typing a name and pressing Enter or *Add artist*. Existing artists autocomplete; a new name creates a new artist. Event numbers are assigned automatically.
- **Tickets:** in the same form, set how many **Regular**, **VIP** and **Floor** tickets exist and the price of each type. Ticket ids are automatic. Floor tickets get the seat `FLOOR`; Regular and VIP seats are left empty (NULL). The total can't exceed the venue's capacity. When editing, raising a total adds tickets at the price shown; lowering it removes unsold tickets only (sold tickets can't be removed).
- **View tickets:** the button on each event opens every ticket for it: type, seat, price, whether it's **Available** or **Sold**, and the **Booking #** (plus booking id) when sold. Filter by availability or type; long lists are paged. This reads from the `event_tickets` view in the `.sql` file.
- **Remove:** deletes the event, its lineup and its unsold tickets. An event with sold tickets can't be removed.

**Members** (staff and manager)
- Lists every member with age, sex, phone, reward tier, tickets bought, how many more tickets until the next tier, and number of bookings.
- **Find Members:** search by name, phone or member #, and/or filter by tier. *Clear* shows everyone again.
- **Add / edit a member:** click *+ Add new member* (or *Edit* on a row). Member numbers are assigned automatically. Tiers upgrade on their own as a member buys tickets. **Only a manager can change a member's reward tier by hand**; staff see it greyed out. New members made by staff start at the base tier.
- **View bookings:** opens one member's bookings (booking #, date, payment method, ticket count, total) and every ticket they hold with its event, seat and price.
- **Remove:** deletes a member. A member with bookings can't be removed.

**Rewards** (manager; staff only if turned on)
- Lists every reward tier with its minimum tickets, benefits and how many members are on it.
- **Add / edit / remove tiers:** change a tier's name, minimum tickets and benefits. Tier numbers are assigned automatically.
- Rules: every tier needs its own minimum; one tier must stay at 0 tickets (the base tier, which can't be removed); a tier with members on it can't be removed. Changing a minimum doesn't move existing members right away. They change tier the next time they buy tickets.

**Employees, Venues, Artists**
- Managers see these pages in the main menu with Events and Members; staff only get them if a manager turns them on (Admin tools > Permissions). Each page works like Events and Members: a list, a search box plus one filter (Employees by venue, Venues by state, Artists by genre), *Edit*, *Remove*, and a *+ Add new* form. Ids are assigned automatically.
- Venues and Artists also show how many events they're used by (Venues: employees too).
- Rules: a venue can't be removed while it has events or employees; an artist can't be removed while they're on an event's lineup; an employee must belong to a venue.

**Admin tools > Tables** (manager only)
- **Open** a table to see its **Structure**: every column with its data type, whether it allows NULL, its default value, and badges for `PK` (primary key), `FK` (foreign key) and "used by" (another table points at it).
- **Add column:** type a name, pick a data type (INT, BIGINT, DECIMAL, DOUBLE, CHAR, VARCHAR, TEXT, DATE, TIME, DATETIME, TIMESTAMP, BOOLEAN), fill the size if it has one (e.g. DECIMAL `10,2`, VARCHAR `255`) and an optional default. Leave the default blank for NULL. The default is checked against the type.
- **Remove column:** the *Remove* button on each row. **Primary keys and foreign keys can't be removed**, nor columns another table points at, nor columns the Events / Members / Rewards pages need: you get an error instead.
- **SQL for this table:** type your own `ALTER TABLE ...` for that table (add, modify, rename or drop columns, indexes, etc.). Dropping or renaming a primary key / foreign key (or the column behind one) and renaming the table are refused. One statement at a time, no comments. If it fails, your text stays in the box.
- The records of the table are listed below the structure, with add / edit / delete.

**Admin tools > Permissions** (manager only)
- **Pages:** for each page in the main menu, choose *Hidden*, *View only* or *View & edit* for staff. By default staff only get Events and Members. A page also needs the table permissions listed next to it; the Status column tells you if something is missing.
- **Tables & views:** pick, for every one, what **staff** may do: *No access*, *Read*, or *Read & write* (add, edit, remove rows). Views are read-only.
- *Save permissions* applies it to the real MySQL staff user, so it holds everywhere. *Reset to defaults* restores the recommended settings.
- Staff only see what they're allowed to: a page without read access disappears from their sidebar, and without write access the add / edit / remove options simply aren't shown (no error messages). The panel at the bottom shows which pages are currently OK.
- Defaults: write on Concert, Concert_Performer, Performer, Ticket, Customer; read on Reward_Tier, Venue, Booking and the views; no access to Employee. The Customer **tier** is always read-only for staff.

## Roles (sidebar, bottom)
Everyone starts as **Staff**. To become **Manager**, type the manager password in the sidebar box and click *Switch to Manager*. *Switch to Staff* goes back.

| | Staff | Manager |
|---|---|---|
| Events and Members pages | Yes | Yes |
| Rewards, Employees, Venues, Artists pages | Off by default (manager can turn on) | Yes |
| Change a member's reward tier | No | Yes |
| Admin tools (Overview, Tables, Permissions, Triggers) | Hidden | Yes: full database access |

Staff connects to MySQL as `concert_staff` (created at the bottom of the `.sql` file), so the database enforces the limits too (no schema changes, and only the access set on the Permissions page). Re-importing the `.sql` file resets staff to the defaults.

## Tips
- Admin tools: leave a field blank to store NULL; `*` marks primary keys. Deletes can fail if another table references the record.
- The Queries and Views admin pages were removed (the views `loyalty`, `tier_summary` and `event_tickets` still exist in the database and show up on the Permissions page).
- If the site was set up from an older `.sql` file, adding events and tickets still works (ids use highest + 1), but re-import to get true auto-increment, the `event_tickets` view and the default staff permissions. Ticket seats must be allowed to be NULL (the new `.sql` does this).
- Sold-out flag: `update_ticket` sets an event to sold out once every ticket has a booking, and `ticket_reopen` clears it again when a ticket's booking is removed (booking id set back to empty).
- A database trigger (`ticket_capacity_check`) blocks any ticket insert that would push an event past its venue's capacity and shows a "venue capacity exceeded" warning. The Events form also checks this before saving. For very large venues, creating all the tickets takes a bit longer because the trigger checks every row.
- The old rule "one ticket per seat per concert" (`UNIQUE (concert_id, seat_num)`) was removed, since all Floor tickets share the seat `FLOOR`.

## AI Use
- Claude used for writing of PHP file and adjustment of triggers and views to align with website functionallity.
