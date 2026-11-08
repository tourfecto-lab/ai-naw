from django.apps import AppConfig


class TourfectoConnectorConfig(AppConfig):
    name = "tourfecto_connector"
    verbose_name = "Tourfecto SEO connector"

    def ready(self):
        from . import checks  # noqa: F401
