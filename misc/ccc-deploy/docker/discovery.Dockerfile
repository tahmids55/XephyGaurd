FROM python:3.12.16-slim@sha256:191083cdf6c7bda8c76158983163ead5d5cf7b77cf3033e805bb0f5296f51b4b
COPY misc/ccc-deploy/services/discovery.py /opt/xephyguard/discovery.py
USER nobody
CMD ["python", "/opt/xephyguard/discovery.py"]
