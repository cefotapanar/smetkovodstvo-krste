# -*- coding: utf-8 -*-
"""Врска со серверот преку /api/v1 (договорот е во ../API.md)."""

from .client import ApiClient  # noqa: F401
from .errors import (  # noqa: F401
    ApiError,
    ClientOutdated,
    Conflict,
    Invalid,
    NoConnection,
    NoPermission,
    NotLoggedIn,
    SchemaOutdated,
    ServerBroke,
)
