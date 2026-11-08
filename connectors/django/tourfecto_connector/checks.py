"""Fail visibly during deployment instead of silently using a process-local cache."""
from django.conf import settings
from django.core.cache import caches
from django.core.checks import Error, Warning, register
from django.core.exceptions import ImproperlyConfigured

from .conf import get_config


@register()
def connector_checks(app_configs, **kwargs):
    try:
        config = get_config()
    except ImproperlyConfigured as exc:
        return [Error(str(exc), id="tourfecto.E001")]
    problems = []
    chain = list(settings.MIDDLEWARE)
    own = "tourfecto_connector.middleware.TourfectoSeoMiddleware"
    if own not in chain:
        problems.append(Error("Add TourfectoSeoMiddleware to MIDDLEWARE.", id="tourfecto.E002"))
    else:
        position = chain.index(own)
        inner = ("django.contrib.sessions.middleware.SessionMiddleware", "django.middleware.csrf.CsrfViewMiddleware",
                 "django.contrib.auth.middleware.AuthenticationMiddleware")
        if any(name in chain and chain.index(name) < position for name in inner):
            problems.append(Error("Place TourfectoSeoMiddleware before SessionMiddleware, CsrfViewMiddleware and AuthenticationMiddleware so its response guard sees their final cookies.", id="tourfecto.E004"))
        outer = ("django.middleware.gzip.GZipMiddleware", "django.middleware.http.ConditionalGetMiddleware")
        if any(name in chain and chain.index(name) > position for name in outer):
            problems.append(Error("Place GZipMiddleware and ConditionalGetMiddleware before TourfectoSeoMiddleware so compression and validators run after HTML edits.", id="tourfecto.E005"))
    try:
        backend = caches[config["CACHE_ALIAS"]]
        if backend.__class__.__module__ in ("django.core.cache.backends.locmem", "django.core.cache.backends.dummy"):
            problems.append(Error("Use a shared FileBasedCache, Redis or Memcached cache: the refresh command and web workers run in different processes.", id="tourfecto.E003"))
    except Exception:
        problems.append(Error("The configured Tourfecto cache alias is unavailable.", id="tourfecto.E006"))
    if config["GUIDES_ENABLED"]:
        from .views import guides_ready
        if not guides_ready(config):
            problems.append(Error("Guides require the explicit /guides/ URL include and both configured templates inheriting the website's own layout.", id="tourfecto.E007"))
    return problems
