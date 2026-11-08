from django.core.management.base import BaseCommand, CommandError

from tourfecto_connector.conf import get_config
from tourfecto_connector.rules import RulesError, refresh_rules


class Command(BaseCommand):
    help = "Fetch and validate approved Tourfecto rules into the shared cache. Schedule once per minute."

    def handle(self, *args, **options):
        try:
            snapshot = refresh_rules(get_config())
        except RulesError as exc:
            raise CommandError(str(exc)) from None
        rules = snapshot["rules"]
        self.stdout.write(self.style.SUCCESS(
            f"Tourfecto rules refreshed: {len(rules.get('page_rules', {}))} pages, {len(rules.get('articles', {}))} approved guides."
        ))
