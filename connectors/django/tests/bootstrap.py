import os
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "tests.settings")
import django
from django.apps import apps
if not apps.ready:
    django.setup()
