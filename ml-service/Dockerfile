FROM python:3.12-slim

WORKDIR /app

# The demo installs the test tools too; docker-compose.prod.yml builds with requirements.txt only.
ARG REQUIREMENTS=requirements-dev.txt
COPY requirements.txt requirements-dev.txt ./
RUN pip install --no-cache-dir --root-user-action=ignore -r ${REQUIREMENTS}

COPY . .

EXPOSE 8001
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8001"]
