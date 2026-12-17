#!/usr/bin/env python3
"""
Fill the empty local gm_* PostgreSQL tables with fake emails, shaped like the
rows import_mbox.py writes.

Setup:
    python3 -m venv .venv
    .venv/bin/pip install "psycopg[binary]" Faker

Usage:
    .venv/bin/python create_gmail_fixtures.py [--messages N] [--env PATH]

One-time and local only. It never deletes anything, and it refuses to run when:
  - APP_ENV in the .env file is not "local"
  - PGSQL_HOST is not this machine
  - any gm_* table already has rows
There is deliberately no option to override these checks.
"""
import argparse
import html
import json
import os
import random
import re
import sys
from datetime import datetime, timedelta, timezone
from email.utils import format_datetime, formataddr

import psycopg
from faker import Faker

HERE = os.path.dirname(os.path.abspath(__file__))

TABLES = ("gm_messages", "gm_labels", "gm_message_labels",
          "gm_addresses", "gm_message_recipients", "gm_attachments")
LOCAL_HOSTS = ("127.0.0.1", "localhost", "::1")

OWNER = ("Local User", "me@example.com")

ATTACHMENT_TYPES = {
    "pdf": "application/pdf",
    "jpg": "image/jpeg",
    "csv": "text/csv",
    "docx": "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    "zip": "application/zip",
}

fake = Faker("en_US")


# --------------------------------------------------------------------------- config

def load_env(path):
    """Same .env parsing as import_mbox.py."""
    env = {}
    with open(path) as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            v = v.strip()
            if len(v) >= 2 and v[0] == v[-1] and v[0] in "'\"":
                v = v[1:-1]
            env[k.strip()] = v
    return env


def require_local(env):
    if env.get("APP_ENV") != "local":
        sys.exit(f'Refusing to run: APP_ENV is "{env.get("APP_ENV", "")}", not "local".')
    if env.get("PGSQL_HOST", "127.0.0.1") not in LOCAL_HOSTS:
        sys.exit("Refusing to run: PGSQL_HOST is not this machine.")


def require_empty_tables(cur):
    for table in TABLES:
        cur.execute("SELECT to_regclass(%s)", (table,))
        if cur.fetchone()[0] is None:
            sys.exit(f"Table {table} does not exist.")
    # Serialises two simultaneous runs, so the second one sees the first one's rows.
    cur.execute("LOCK TABLE gm_messages IN SHARE ROW EXCLUSIVE MODE")
    for table in TABLES:
        cur.execute(f"SELECT EXISTS (SELECT 1 FROM {table})")
        if cur.fetchone()[0]:
            sys.exit(f"Refusing to run: {table} already has rows. Nothing was changed.")


# --------------------------------------------------------------------------- fake data

def chance(percent):
    return random.random() * 100 < percent


def random_date():
    return fake.date_time_between(start_date="-8y", end_date="now", tzinfo=timezone.utc)


def received_labels():
    labels = [random.choice(["Inbox", "Inbox", "Inbox", "Archived", "Trash"]),
              "Unread" if chance(25) else "Opened"]
    for label, percent in (("Important", 30), ("Starred", 8), ("Family", 8), ("Work", 10)):
        if chance(percent):
            labels.append(label)
    return labels


def fake_attachments():
    """Metadata only: like import_mbox.py without --store-attachments, "data" stays NULL."""
    out = []
    for _ in range(random.randint(1, 3)):
        ext = random.choice(list(ATTACHMENT_TYPES))
        is_inline = ext == "jpg" and chance(50)
        out.append({
            "filename": f"{fake.slug()}.{ext}",
            "content_type": ATTACHMENT_TYPES[ext],
            "content_id": fake.uuid4() if is_inline else None,
            "is_inline": is_inline,
            "size_bytes": random.randint(2_000, 5_000_000),
            "sha256": fake.sha256(),
        })
    return out


class FixtureBuilder:
    def __init__(self, cur):
        self.cur = cur
        self.label_cache = {}
        self.addr_cache = {}
        self.people = [(fake.name(), fake.unique.safe_email()) for _ in range(40)]
        self.companies = []
        for _ in range(15):
            name = fake.unique.company()
            slug = re.sub(r"[^a-z0-9]+", "-", name.lower()).strip("-")
            self.companies.append((name, f"no-reply@{slug}.example.com"))

    def build(self, count):
        while count > 0:
            kind = random.choice(["personal", "personal", "company", "company", "company", "spam"])
            if kind == "personal":
                length = min(count, random.randint(1, 6))
                self.conversation(length)
                count -= length
            else:
                self.bulk_message(is_spam=kind == "spam")
                count -= 1

    def conversation(self, length):
        """A back-and-forth between the mailbox owner and one person, sometimes with others on cc."""
        person = random.choice(self.people)
        cc = random.sample([p for p in self.people if p != person], 2) if chance(25) else []
        subject = fake.sentence(nb_words=5).rstrip(".")
        sent_at = random_date()
        from_owner = chance(30)
        thread_id, references = None, []

        for i in range(length):
            text = "\n\n".join(fake.paragraphs(nb=random.randint(1, 4)))
            # Some mail clients only send plain text.
            body_html = "<p>" + html.escape(text).replace("\n\n", "</p><p>") + "</p>" if chance(75) else None
            gmail_id, message_id = self.insert_message(
                thread_id=thread_id,
                references=references,
                subject=subject if i == 0 else f"Re: {subject}",
                sender=OWNER if from_owner else person,
                to=person if from_owner else OWNER,
                cc=cc,
                sent_at=sent_at,
                text=text,
                body_html=body_html,
                labels=["Sent", "Opened"] if from_owner else received_labels(),
                attachments=fake_attachments() if chance(20) else [],
            )
            thread_id = thread_id or gmail_id
            references.append(message_id)
            from_owner = not from_owner
            sent_at = min(sent_at + timedelta(minutes=random.randint(5, 2880)), datetime.now(timezone.utc))

    def bulk_message(self, is_spam):
        """A newsletter, receipt or spam message: one-way, and often HTML only."""
        company = random.choice(self.companies)
        if is_spam:
            subject = " ".join(fake.words(4)).upper() + "!!!"
            labels = ["Spam", "Unread"]
        else:
            subject = random.choice([
                f"Your receipt from {company[0]}",
                f"Your order #{fake.numerify('######')} has shipped",
                "Your statement is ready",
                " ".join(fake.words(5)).capitalize(),
            ])
            labels = received_labels() + [random.choice(["Category Promotions", "Category Updates"])]
        text = fake.paragraph(nb_sentences=6)
        self.insert_message(
            thread_id=None,
            references=[],
            subject=subject,
            sender=company,
            to=OWNER,
            cc=[],
            sent_at=random_date(),
            text=text if chance(50) else None,
            body_html=f"<html><body><h1>{html.escape(subject)}</h1><p>{html.escape(text)}</p></body></html>",
            labels=labels,
            attachments=fake_attachments() if not is_spam and chance(10) else [],
        )

    # ----------------------------------------------------------------------- inserts

    def label_id(self, name):
        if name not in self.label_cache:
            self.cur.execute("INSERT INTO gm_labels (name) VALUES (%s) RETURNING id", (name,))
            self.label_cache[name] = self.cur.fetchone()[0]
        return self.label_cache[name]

    def address_id(self, name, email):
        if email not in self.addr_cache:
            self.cur.execute(
                "INSERT INTO gm_addresses (email, display_name) VALUES (%s, %s) RETURNING id", (email, name))
            self.addr_cache[email] = self.cur.fetchone()[0]
        return self.addr_cache[email]

    def insert_message(self, *, thread_id, references, subject, sender, to, cc, sent_at,
                       text, body_html, labels, attachments):
        gmail_id = fake.unique.numerify("18#################")
        thread_id = thread_id or gmail_id
        message_id = f"{fake.uuid4()}@mail.example.com"
        in_reply_to = references[-1] if references else None
        references_hdr = " ".join(f"<{r}>" for r in references) or None
        date_raw = format_datetime(sent_at)
        delivered = sender != OWNER

        headers = {
            "X-GM-THRID": [thread_id],
            "X-Gmail-Labels": [",".join(labels)],
            "Message-ID": [f"<{message_id}>"],
            "Date": [date_raw],
            "From": [formataddr(sender)],
            "To": [formataddr(to)],
            "Subject": [subject],
        }
        if cc:
            headers["Cc"] = [", ".join(formataddr(a) for a in cc)]
        if delivered:
            headers["Delivered-To"] = [OWNER[1]]
        if references:
            headers["In-Reply-To"] = [f"<{in_reply_to}>"]
            headers["References"] = [references_hdr]
        headers = json.dumps(headers)

        snippet = text or html.unescape(re.sub(r"<[^>]+>", " ", body_html))
        size = (len(headers) + len(text or "") + len(body_html or "")
                + sum(a["size_bytes"] for a in attachments))

        self.cur.execute(
            """INSERT INTO gm_messages
               (gmail_msg_id, gmail_thread_id, message_id, in_reply_to, references_hdr, subject,
                from_name, from_email, sent_at, date_raw, body_text, body_html, snippet,
                size_bytes, has_attachments, is_unread, headers)
               VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s::jsonb) RETURNING id""",
            (gmail_id, thread_id, message_id, in_reply_to, references_hdr, subject,
             sender[0], sender[1], sent_at, date_raw, text, body_html, " ".join(snippet.split())[:300],
             size, any(not a["is_inline"] for a in attachments), "Unread" in labels, headers))
        mid = self.cur.fetchone()[0]

        self.cur.executemany(
            "INSERT INTO gm_message_labels (message_id, label_id) VALUES (%s,%s)",
            [(mid, self.label_id(label)) for label in labels])

        recipients = [("from", *sender), ("to", *to)] + [("cc", *a) for a in cc]
        if delivered:
            recipients.append(("delivered_to", None, OWNER[1]))
        self.cur.executemany(
            "INSERT INTO gm_message_recipients (message_id, address_id, kind, name) VALUES (%s,%s,%s,%s)",
            [(mid, self.address_id(name, email), kind, name) for kind, name, email in recipients])

        if attachments:
            self.cur.executemany(
                "INSERT INTO gm_attachments (message_id, filename, content_type, content_id, "
                "is_inline, size_bytes, sha256) VALUES (%s,%s,%s,%s,%s,%s,%s)",
                [(mid, a["filename"], a["content_type"], a["content_id"], a["is_inline"],
                  a["size_bytes"], a["sha256"]) for a in attachments])

        return gmail_id, message_id


# --------------------------------------------------------------------------- main

def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--messages", type=int, default=500, help="how many fake messages to create")
    ap.add_argument("--env", default=os.path.join(HERE, ".env"))
    args = ap.parse_args()
    if args.messages < 1:
        ap.error("--messages must be at least 1")

    env = load_env(args.env)
    require_local(env)

    # One transaction: if anything fails, the tables stay empty and the script can be run again.
    with psycopg.connect(
        host=env.get("PGSQL_HOST", "127.0.0.1"),
        port=env.get("PGSQL_PORT", "5432"),
        dbname=env["PGSQL_DATABASE"],
        user=env["PGSQL_USERNAME"],
        password=env.get("PGSQL_PASSWORD", ""),
    ) as conn, conn.cursor() as cur:
        require_empty_tables(cur)
        FixtureBuilder(cur).build(args.messages)
        counts = {}
        for table in TABLES:
            cur.execute(f"SELECT count(*) FROM {table}")
            counts[table] = cur.fetchone()[0]

    for table, count in counts.items():
        print(f"  {table}: {count}")
    print("Gmail fixtures created.")


if __name__ == "__main__":
    main()
