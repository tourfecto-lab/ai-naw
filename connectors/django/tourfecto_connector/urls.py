from django.urls import path

from . import views

app_name = "tourfecto_connector"
urlpatterns = [
    path("", views.index, name="index"),
    path("sitemap.xml", views.sitemap, name="sitemap"),
    path("<slug:slug>", views.article, name="article"),
]
