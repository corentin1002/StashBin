#!/bin/sh
# Stands in for sendmail in the test container: keeps the last message where the
# suites can read it, and refuses what is addressed to refused@example.org.
cat > /tmp/stashbin-mail
! grep -qi '^To: refused@example\.org' /tmp/stashbin-mail
