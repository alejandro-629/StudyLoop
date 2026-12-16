"""Writes tests/fixtures/fsrs-reference.json from py-fsrs, the open-source
reference implementation of FSRS maintained by the Open Spaced Repetition
project (https://github.com/open-spaced-repetition/py-fsrs).

The reference runs with the settings StudyLoop's Fsrs class uses: default
FSRS-6 parameters, desired retention 0.9, maximum interval 36,500 days, no
learning or relearning steps and no fuzzing. Reviews happen at 12:00 UTC on
whole days, so py-fsrs's elapsed days equal StudyLoop's study-day difference.

    python -m venv venv && venv/bin/pip install fsrs==6.3.4
    venv/bin/python -I tools/fsrs_reference.py > tests/fixtures/fsrs-reference.json
"""

import json
import random
import sys
from datetime import date, datetime, timedelta, timezone
from importlib.metadata import version

from fsrs import Card, Rating, Scheduler

START = date(2026, 1, 5)

# StudyLoop grade (0-5) sent for each FSRS rating.
GRADE_FOR_RATING = {Rating.Again: 1, Rating.Hard: 3, Rating.Good: 4, Rating.Easy: 5}


def scheduler() -> Scheduler:
    return Scheduler(
        desired_retention=0.9,
        learning_steps=(),
        relearning_steps=(),
        maximum_interval=36500,
        enable_fuzzing=False,
    )


def run(name: str, description: str, steps: list[tuple[str, Rating]]) -> dict:
    """steps: (when, rating); when is "due" (on the due day), "+N" (N days after
    the previous review) or "due+N" / "due-N" (relative to the due day)."""
    s = scheduler()
    card = Card(card_id=1)
    day = START
    reviews = []
    for when, rating in steps:
        if reviews:
            last = date.fromisoformat(reviews[-1]["expect"]["dueOn"])
            previous = date.fromisoformat(reviews[-1]["studyDay"])
            if when == "due":
                day = last
            elif when.startswith("due"):
                day = max(previous, last + timedelta(days=int(when[3:])))
            else:
                day = previous + timedelta(days=int(when))
        at = datetime(day.year, day.month, day.day, 12, tzinfo=timezone.utc)
        card, _ = s.review_card(card, rating, review_datetime=at)
        interval = (card.due.date() - day).days
        reviews.append({
            "studyDay": day.isoformat(),
            "rating": rating.name.lower(),
            "grade": GRADE_FOR_RATING[rating],
            "expect": {
                "stability": card.stability,
                "difficulty": card.difficulty,
                "intervalDays": interval,
                "dueOn": card.due.date().isoformat(),
            },
        })
    return {"name": name, "description": description, "reviews": reviews}


def main() -> None:
    A, H, G, E = Rating.Again, Rating.Hard, Rating.Good, Rating.Easy
    cases = [
        run("good-streak", "Eight Good answers, each on its due day.", [("due", G)] * 8),
        run("easy-streak", "Easy answers on the due day until the interval reaches the 36,500-day cap.", [("due", E)] * 14),
        run("hard-streak", "Hard answers on the due day: the hard penalty keeps intervals short.", [("due", H)] * 8),
        run("first-answer-each-rating-again", "A first Again, then Good answers.", [("due", A)] + [("due", G)] * 4),
        run("first-answer-hard", "A first Hard, then Good answers.", [("due", H)] + [("due", G)] * 4),
        run("lapse-after-streak", "Five Good answers, a lapse, then recovery.", [("due", G)] * 5 + [("due", A)] + [("due", G)] * 4),
        run("same-day-repeats", "Reviews on the same study day use the short-term stability formula.",
            [("due", G), ("+0", G), ("+0", A), ("+0", E), ("due", G), ("+0", H), ("due", G)]),
        run("overdue-reviews", "Reviews well after the due day raise stability more on success.",
            [("due", G), ("due+3", G), ("due+20", G), ("due+90", G), ("due+200", A), ("due+10", G)]),
        run("early-reviews", "Reviews before the due day raise stability less.",
            [("due", G), ("+1", G), ("+1", G), ("due-5", G), ("due-10", E), ("+2", H)]),
        run("difficulty-floor-and-ceiling", "Many Easy answers push difficulty to 1, many Again answers to 10.",
            [("due", E)] * 6 + [("due", A)] * 10 + [("due", G)] * 2),
    ]
    rng = random.Random(20261216)
    for n in range(1, 21):
        steps = []
        for _ in range(rng.randint(6, 16)):
            rating = rng.choices([A, H, G, E], weights=[2, 2, 5, 2])[0]
            when = rng.choice(["due", "due", "+0", f"+{rng.randint(1, 5)}", f"due+{rng.randint(1, 60)}", f"due-{rng.randint(1, 10)}"])
            steps.append((when, rating))
        steps[0] = ("due", steps[0][1])
        cases.append(run(f"random-{n:02d}", "Seeded random history (seed 20261216).", steps))

    s = scheduler()
    json.dump({
        "algorithm": "fsrs",
        "reference": {"package": "fsrs (py-fsrs)", "version": version("fsrs")},
        "settings": {
            "parameters": list(s.parameters),
            "desiredRetention": s.desired_retention,
            "maximumInterval": s.maximum_interval,
            "learningSteps": [],
            "relearningSteps": [],
            "fuzzing": False,
        },
        "cases": cases,
    }, sys.stdout, indent=2)
    sys.stdout.write("\n")


if __name__ == "__main__":
    main()
