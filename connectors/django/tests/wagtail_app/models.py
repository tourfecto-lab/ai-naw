from django.db import models
from wagtail.models import Page


class DivingPage(Page):
    body = models.TextField(blank=True)
    template = "wagtail-home.html"
