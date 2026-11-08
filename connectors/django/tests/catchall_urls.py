"""A common deployment mistake: Wagtail's catchall comes before the guide include."""
from django.urls import include, path, re_path
from tests.urls import page

urlpatterns = [
    re_path(r"^.*$", page),
    path("guides/", include("tourfecto_connector.urls")),
]
