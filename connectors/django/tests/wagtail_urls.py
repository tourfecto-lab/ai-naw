from django.urls import include, path
from wagtail import urls as wagtail_urls
from tests.urls import form

urlpatterns = [
    path("contact/", form),
    path("guides/", include("tourfecto_connector.urls")),
    path("", include(wagtail_urls)),
]
